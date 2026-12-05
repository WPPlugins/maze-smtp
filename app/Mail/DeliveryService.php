<?php
/**
 * The delivery lifecycle.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Log\Logger;
use MazeSmtp\Mail\Routing\Router;
use MazeSmtp\Mail\Transports\TransportRegistry;
use MazeSmtp\Models\Connection;
use MazeSmtp\Models\Message;
use MazeSmtp\Support\Settings;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Moves one message from capture to a final state.
 *
 * ```
 * capture ─► row `pending` ─► simulate? ─► `simulated`
 *               │
 *               ▼
 *   attempt 1 (resolved connection) ── ok ─► `delivered`
 *               │ fail
 *               ├─ permanent class ─► `failed` (final)
 *               ├─ retry 1: fallback connection, inline, if set, available and the request is still young
 *               │           ── ok ─► `delivered`
 *               └─ `retry_scheduled` ─► worker: the next retry at +60 s / +5 min / +15 min (a fallback that could
 *                                       not run inline is due at once) ── ok ─► `delivered`
 *                                          └─ after retry 3, or a permanent class ─► `failed` (final)
 * ```
 *
 * At most 1 + 3 attempts. Every attempt appends compact delivery details to the message row, so the log keeps the
 * whole story without another table. `wp_mail()` returns `true` once a message is delivered or waiting for a retry, `false` when it failed for
 * good (OD-13). A message whose request died mid-send is picked up by the worker (see {@see RetryWorker}).
 *
 * @since 0.1.0
 */
class DeliveryService
{
    protected const KIND_INITIAL = 'initial';
    protected const KIND_FALLBACK = 'fallback';
    protected const KIND_RETRY = 'retry';
    protected const KIND_SIMULATION = 'simulation';

    /** Automatic retries after the first attempt. */
    public const MAX_RETRIES = 3;

    /** Seconds before each deferred retry, by retry number. */
    public const BACKOFF = [1 => 60, 2 => 300, 3 => 900];

    /**
     * Seconds the first attempt may take before the fallback is left to the worker instead of running inline, so a
     * hanging server does not keep the visitor's page waiting twice.
     */
    public const INLINE_BUDGET = 10;

    /** Characters of an error message kept in the log. */
    public const ERROR_LIMIT = 2000;

    /** Bytes of delivery details (SMTP conversation, API reply) kept per attempt. */
    public const DETAILS_LIMIT = 16384;

    protected ?int $forcedConnectionId = null;

    protected ?string $forcedSource = null;

    public function __construct(
        protected MimeBuilder $builder,
        protected TransportRegistry $transports,
        protected Connections $connections,
        protected Router $router,
        protected SenderIdentity $identity,
        protected Settings $settings,
        protected Redactor $redactor,
        protected SourceDetector $sources,
        protected Logger $logger,
    ) {
    }

    /**
     * Send the next captured message through a given connection and label its source (test emails).
     *
     * @since 0.1.0
     */
    public function forceNext(?int $connectionId, ?string $source = null): void
    {
        $this->forcedConnectionId = $connectionId;
        $this->forcedSource       = $source;
    }

    /**
     * Take over one `wp_mail()` call.
     *
     * @since 0.1.0
     *
     * @return bool|null What `wp_mail()` returns; `null` hands the call back to core (fail-open, OD-15).
     */
    public function capture(MailMessage $mail): ?bool
    {
        $forcedConnectionId = $this->forcedConnectionId;
        $source             = $this->forcedSource ?? $this->sources->detect();
        $this->forceNext(null);

        try {
            $message = $this->createMessage($mail, $source);
        } catch (\Throwable $e) {
            // The log is unavailable: never lose the mail because of it; WordPress sends it as it would without us.
            $this->report($e);

            return null;
        }

        try {
            if ($this->settings->bool('simulate')) {
                return $this->simulate($message, $mail, $forcedConnectionId);
            }

            return $this->deliver($message, $mail, $forcedConnectionId);
        } catch (\Throwable $e) {
            $this->report($e);

            // The message reached its final state and a listener of `wp_mail_succeeded`, `wp_mail_failed` or our own
            // actions threw afterwards: the outcome stands.
            if ($message->isFinal()) {
                return $message->status !== Message::FAILED;
            }

            if ($message->attempt_count > 0) {
                $this->finalFailure($message, $mail, FailureClass::Unknown, $e->getMessage());

                return false;
            }

            $message->update([
                'status'      => Message::FAILED,
                'error_class' => FailureClass::Unknown->value,
                'last_error'  => $this->clip('MazeSMTP hit an internal error before sending and handed this message to WordPress: ' . $e->getMessage()),
                'payload'     => null,
            ]);

            return null;
        }
    }

    /**
     * First attempt, then the inline fallback, then the retry ladder.
     *
     * @since 0.1.0
     */
    protected function deliver(Message $message, MailMessage $mail, ?int $forcedConnectionId): bool
    {
        $started = microtime(true);
        [$result, $primary] = $this->attempt($message, $mail, self::KIND_INITIAL, null, $forcedConnectionId);

        if ($result->ok) {
            $this->delivered($message, $mail);

            return true;
        }

        if (!$result->failure?->isRetryable()) {
            $this->finalFailure($message, $mail, $result->failure ?? FailureClass::Unknown, $result->error, $result->code);

            return false;
        }

        // A forced connection (a connection test) reports on that connection alone: no fallback, no retries.
        if ($forcedConnectionId !== null) {
            $this->finalFailure($message, $mail, $result->failure, $result->error, $result->code);

            return false;
        }

        $fallback = $this->router->fallback([(int) $primary->id]);
        if ($fallback !== null && microtime(true) - $started >= self::INLINE_BUDGET) {
            // The first attempt used up the request's patience: the worker tries the fallback within a minute (also
            // when automatic retries are off, since the fallback is not one of them).
            $this->schedule($message, 0);

            return true;
        }

        if ($fallback !== null) {
            $message->retry_count = 1;
            [$result] = $this->attempt($message, $mail, self::KIND_FALLBACK, $fallback);

            if ($result->ok) {
                $this->delivered($message, $mail);

                return true;
            }

            if (!$result->failure?->isRetryable()) {
                $this->finalFailure($message, $mail, $result->failure ?? FailureClass::Unknown, $result->error, $result->code);

                return false;
            }
        }

        return $this->scheduleOrFail($message, $mail, $result);
    }

    /**
     * Run a deferred retry for a message the worker has claimed.
     *
     * @since 0.1.0
     */
    public function retry(Message $message): void
    {
        $payload = $message->payload;
        if (!is_array($payload) || $payload === []) {
            $this->finalFailure($message, null, FailureClass::Config, 'The original message is no longer stored, so it cannot be retried.');

            return;
        }

        $mail = MailMessage::fromPayload($payload);

        foreach ($mail->attachments as $path) {
            if (!is_readable($path)) {
                $this->finalFailure($message, $mail, FailureClass::AttachmentMissing, sprintf('The attachment %s is no longer on the server.', basename($path)));

                return;
            }
        }

        // No attempt yet means the request died before the first one finished: resolve as a first attempt would.
        $attempts   = $this->attemptsOf($message);
        $connection = null;
        $kind       = self::KIND_RETRY;
        if ($attempts !== []) {
            $tried      = array_map(static fn (array $attempt): int => (int) ($attempt['connection_id'] ?? 0), $attempts);
            $connection = $this->router->retry($tried);
            // The first try of the fallback (left to the worker when the first attempt was slow) is labelled as such.
            if ($connection->id > 0 && $this->router->fallback($tried)?->id === $connection->id) {
                $kind = self::KIND_FALLBACK;
            }
        }

        $message->retry_count = $message->retry_count + 1;

        try {
            [$result] = $this->attempt($message, $mail, $kind, $connection);
        } catch (\Throwable $e) {
            // An internal error counts as a failed retry, so a message that keeps hitting it still runs out of
            // retries instead of looping.
            $this->report($e);
            $result = TransportResult::failed(FailureClass::Unknown, 'MazeSMTP hit an internal error during the retry: ' . $e->getMessage());
        }

        if ($result->ok) {
            $this->delivered($message, $mail);

            return;
        }

        if (!$result->failure?->isRetryable()) {
            $this->finalFailure($message, $mail, $result->failure ?? FailureClass::Unknown, $result->error, $result->code);

            return;
        }

        $this->scheduleOrFail($message, $mail, $result);
    }

    /**
     * After a temporary failure: schedule the next retry, or fail for good when none is left.
     *
     * @since 0.1.0
     */
    protected function scheduleOrFail(Message $message, MailMessage $mail, TransportResult $result): bool
    {
        $next = $message->retry_count + 1;

        if (!$this->settings->bool('retry_enabled') || $next > self::MAX_RETRIES) {
            $this->finalFailure($message, $mail, $result->failure ?? FailureClass::Unknown, $result->error, $result->code);

            return false;
        }

        $this->schedule($message, self::BACKOFF[$next]);

        return true;
    }

    /**
     * Hand the message to the worker, due in `$delay` seconds.
     *
     * @since 0.1.0
     */
    protected function schedule(Message $message, int $delay): void
    {
        $due = gmdate('Y-m-d H:i:s', time() + $delay);
        $message->update([
            'status'          => Message::RETRY_SCHEDULED,
            'retry_count'     => $message->retry_count,
            'next_attempt_at' => $due,
            'claimed_at'      => null,
        ]);
    }

    /**
     * Build, resolve, send and record one attempt.
     *
     * @since 0.1.0
     *
     * @param Connection|null $connection The connection to use; `null` asks the router (or takes the forced one).
     * @return array{0: TransportResult, 1: Connection}
     */
    protected function attempt(Message $message, MailMessage $mail, string $kind, ?Connection $connection, ?int $forcedConnectionId = null): array
    {
        $started = microtime(true);
        $mailer  = null;

        try {
            $mailer     = $this->builder->build($mail);
            $connection ??= $this->firstConnection($mailer, $mail, $forcedConnectionId);
            $this->identity->apply($mailer, $connection);
            $result = $this->precheck($mailer, $connection) ?? $this->send($mailer, $connection);
        } catch (BuildException $e) {
            $connection ??= $this->connections->primary();
            $result = TransportResult::failed($e->failure, $e->getMessage(), $e->failureCode);
        }

        $this->recordEnvelope($message, $mailer);
        $this->recordAttempt($message, $connection, $kind, $result, $started);

        return [$result, $connection];
    }

    /**
     * The connection for a first attempt: the one a test names (absolute: no routing, no filter, even when it is
     * turned off, so the test reports on that connection), else the router's choice for the built From.
     *
     * @since 0.1.0
     */
    protected function firstConnection(PHPMailer $mailer, MailMessage $mail, ?int $forcedConnectionId): Connection
    {
        if ($forcedConnectionId !== null && ($forced = $this->connections->find($forcedConnectionId)) !== null) {
            return $forced;
        }

        return $this->router->first((string) $mailer->From, $mail->toAtts());
    }

    /**
     * Hand the built message to the connection's transport. Transports report failures as results; anything they
     * throw is recorded as an unknown, retryable failure of this attempt (the message may have left already, so it
     * is not handed back to WordPress).
     *
     * @since 0.1.0
     */
    protected function send(PHPMailer $mailer, Connection $connection): TransportResult
    {
        $transport = $this->transports->get((string) $connection->mailer);
        if ($transport === null) {
            return TransportResult::failed(FailureClass::Config, sprintf('No transport handles "%s" connections.', $connection->mailer));
        }

        try {
            return $transport->send($mailer, $connection);
        } catch (\Throwable $e) {
            $this->report($e);

            return TransportResult::failed(FailureClass::Unknown, 'The transport stopped with an internal error: ' . $e->getMessage());
        }
    }

    /**
     * Failures that need no transport: an unusable connection or a message no server would take.
     *
     * @since 0.1.0
     */
    protected function precheck(PHPMailer $mailer, Connection $connection): ?TransportResult
    {
        if ($connection->id > 0 && !$this->connections->isAvailable($connection)) {
            return TransportResult::failed(
                FailureClass::Config,
                $connection->enabled
                    ? sprintf('The connection "%s" cannot send: %s', $connection->name, (string) $this->connections->problem($connection))
                    : sprintf('The connection "%s" is turned off.', $connection->name)
            );
        }

        if (!is_email((string) $mailer->From)) {
            /* translators: %s: the invalid sender email address. */
            $senderError = __('The sender address "%s" is invalid.', 'maze-smtp');

            return TransportResult::failed(
                FailureClass::ContentRejected,
                sprintf($senderError, (string) $mailer->From)
            );
        }

        if ($mailer->getToAddresses() === [] && $mailer->getCcAddresses() === [] && $mailer->getBccAddresses() === []) {
            return TransportResult::failed(FailureClass::RecipientRejected, 'The message has no valid recipient address.');
        }

        if ($mailer->Body === '' && $mailer->AltBody === '' && $mailer->getAttachments() === []) {
            return TransportResult::failed(FailureClass::ContentRejected, 'The message body is empty.');
        }

        return null;
    }

    /**
     * Capture without sending: the exact headers the connection would send, marked `simulated`.
     *
     * @since 0.1.0
     */
    protected function simulate(Message $message, MailMessage $mail, ?int $forcedConnectionId): bool
    {
        $started    = microtime(true);
        $connection = null;
        $mailer     = null;

        try {
            $mailer     = $this->builder->build($mail);
            $connection = $this->firstConnection($mailer, $mail, $forcedConnectionId);
            $this->identity->apply($mailer, $connection);
            $this->transports->get((string) $connection->mailer)?->configure($mailer, $connection);
            $mailer->preSend();
            $result = TransportResult::delivered('Simulation mode is on: the message was logged and not sent.');
        } catch (\Throwable $e) {
            $connection ??= $this->connections->primary();
            $result = TransportResult::failed(FailureClass::ContentRejected, $e->getMessage());
        }

        $this->recordEnvelope($message, $mailer);
        $this->recordAttempt($message, $connection, self::KIND_SIMULATION, $result, $started, 'simulated');

        $message->update($this->finalising([
            'status'      => $result->ok ? Message::SIMULATED : Message::FAILED,
            'error_class' => $result->failure?->value,
            'last_error'  => $result->ok ? null : $result->error,
        ]));

        return $result->ok;
    }

    protected function delivered(Message $message, MailMessage $mail): void
    {
        $message->update($this->finalising([
            'status'          => Message::DELIVERED,
            'retry_count'     => $message->retry_count,
            'next_attempt_at' => null,
            'claimed_at'      => null,
            'error_class'     => null,
            'last_error'      => null,
            'sent_at'         => gmdate('Y-m-d H:i:s'),
        ]));

        // Core parity: the same action core fires after a successful send.
        do_action('wp_mail_succeeded', $mail->toAtts()); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own action, fired as core's wp_mail() fires it.

        /**
         * Fires when a message was accepted by its connection, on the first attempt or a retry.
         *
         * @since 0.1.0
         *
         * @param int                  $message_id
         * @param array<string, mixed> $summary    Masked message summary.
         */
        do_action('maze_smtp_message_sent', $message->id, $this->summary($message));
    }

    protected function finalFailure(Message $message, ?MailMessage $mail, FailureClass $failure, string $error, string $code = ''): void
    {
        $message->update($this->finalising([
            'status'          => Message::FAILED,
            'retry_count'     => $message->retry_count,
            'next_attempt_at' => null,
            'claimed_at'      => null,
            'error_class'     => $failure->value,
            'last_error'      => $this->clip($error),
        ]));

        // Core parity: the same action and error shape core uses when a send fails.
        $data = ($mail?->toAtts() ?? []) + ['phpmailer_exception_code' => $code];
        do_action('wp_mail_failed', new \WP_Error('wp_mail_failed', $error, $data)); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own action, fired as core's wp_mail() fires it.

        /**
         * Fires once when a message failed for good: retries exhausted or a permanent failure.
         *
         * @since 0.1.0
         *
         * @param int                  $message_id
         * @param array<string, mixed> $summary    Masked message summary with `error_class` and `error`.
         */
        do_action('maze_smtp_message_failed', $message->id, $this->summary($message));
    }

    /**
     * Fields every final state writes: the retry payload goes, and the body goes too when body logging is off.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    protected function finalising(array $fields): array
    {
        $fields['payload'] = null;

        if (!$this->settings->bool('log_body')) {
            $fields['body']     = null;
            $fields['alt_body'] = null;
        }

        return $fields;
    }

    protected function createMessage(MailMessage $mail, string $source): Message
    {
        // Retries replay only attachments that exist now; core skips unreadable ones in the same way.
        $attachments = array_filter($mail->attachments, 'is_readable');
        $payload     = new MailMessage($mail->to, $mail->subject, $mail->body, $mail->headers, $attachments, array_filter($mail->embeds, 'is_readable'));

        $meta = [];
        foreach ($attachments as $name => $path) {
            $meta[] = ['name' => is_string($name) ? $name : basename($path), 'size' => is_file($path) ? (filesize($path) ?: null) : null];
        }

        return Message::create([
            'status'        => Message::PENDING,
            'subject'       => $mail->subject,
            'to_list'       => implode(', ', $mail->to),
            'body'          => $this->redactor->redact($mail->body),
            'attachments'   => $meta,
            'source'        => $source,
            'attempt_count' => 0,
            'retry_count'   => 0,
            'payload'       => $payload->toAtts(),
        ]);
    }

    /**
     * What was actually sent: sender, recipients, content type, the full MIME header block and the body.
     *
     * @since 0.1.0
     */
    protected function recordEnvelope(Message $message, ?PHPMailer $mailer): void
    {
        if ($mailer === null) {
            return;
        }

        $addresses = static fn (array $list): array => array_map(
            static fn (array $pair): string => $pair[1] !== '' ? sprintf('%s <%s>', $pair[1], $pair[0]) : $pair[0],
            array_values($list)
        );

        $recipients = [
            'to'       => $addresses($mailer->getToAddresses()),
            'cc'       => $addresses($mailer->getCcAddresses()),
            'bcc'      => $addresses($mailer->getBccAddresses()),
            'reply_to' => $addresses($mailer->getReplyToAddresses()),
        ];

        $fields = [
            'from_email'   => (string) $mailer->From,
            'from_name'    => (string) $mailer->FromName,
            'recipients'   => $recipients,
            'to_list'      => implode(', ', array_map(static fn (array $pair): string => $pair[0], array_values($mailer->getToAddresses()))),
            'content_type' => (string) $mailer->ContentType,
            'body'         => $this->redactor->redact((string) $mailer->Body),
            'alt_body'     => $mailer->AltBody !== '' ? $this->redactor->redact((string) $mailer->AltBody) : null,
        ];

        $headers = $this->headersOf($mailer);
        if ($headers !== '') {
            $fields['headers'] = $this->redactor->redactHeaders($headers);
        }

        $message->update($fields);
    }

    /**
     * The header block of the MIME message PHPMailer assembled (empty when it never got that far).
     *
     * @since 0.1.0
     */
    protected function headersOf(PHPMailer $mailer): string
    {
        $mime = (string) $mailer->getSentMIMEMessage();
        if ($mime === '') {
            return '';
        }

        $parts = preg_split("/\r?\n\r?\n/", $mime, 2);

        return trim((string) ($parts[0] ?? ''));
    }

    protected function recordAttempt(Message $message, Connection $connection, string $kind, TransportResult $result, float $started, ?string $okStatus = null): void
    {
        $number = $message->attempt_count + 1;
        $attemptLog = $message->attempt_log;
        $attemptLog = is_array($attemptLog) ? array_values(array_filter($attemptLog, 'is_array')) : [];
        $attemptLog[] = [
            'number'              => $number,
            'kind'                => $kind,
            'status'              => $result->ok ? ($okStatus ?? Message::DELIVERED) : Message::FAILED,
            'connection_id'       => $connection->id,
            'connection_name'     => $connection->name,
            'mailer'              => $connection->mailer,
            'error_class'         => $result->failure?->value,
            // 64 characters: a named Amazon SES error ("MailFromDomainNotVerifiedException") is longer than the HTTP status.
            'error_code'          => $result->code !== '' ? substr($result->code, 0, 64) : null,
            'error'               => $result->ok ? null : $this->clip($result->error),
            'details'             => $result->details !== '' ? mb_strcut($result->details, 0, self::DETAILS_LIMIT, 'UTF-8') : null,
            'provider_message_id' => $result->providerMessageId,
            'duration_ms'         => (int) round((microtime(true) - $started) * 1000),
            'created_at'          => gmdate('Y-m-d H:i:s'),
        ];

        $message->update([
            'attempt_count'       => $number,
            'attempt_log'         => $attemptLog,
            'connection_id'       => $connection->id,
            'error_class'         => $result->failure?->value,
            'last_error'          => $result->ok ? null : $this->clip($result->error),
            'provider_message_id' => $result->providerMessageId ?? $message->provider_message_id,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function attemptsOf(Message $message): array
    {
        $attempts = $message->attempt_log;

        return is_array($attempts) ? array_values(array_filter($attempts, 'is_array')) : [];
    }

    /**
     * The event payload: enough to alert on, with recipients masked (`j***@example.com`).
     *
     * @since 0.1.0
     * @return array<string, mixed>
     */
    public function summary(Message $message): array
    {
        $to = array_filter(array_map('trim', explode(',', (string) $message->to_list)));

        return [
            'id'            => $message->id,
            'status'        => $message->status,
            'subject'       => (string) $message->subject,
            'to'            => array_values(array_map([self::class, 'mask'], $to)),
            'connection_id' => $message->connection_id,
            'attempts'      => $message->attempt_count,
            'retries'       => $message->retry_count,
            'error_class'   => $message->error_class,
            'error'         => $message->last_error,
            'source'        => $message->source,
        ];
    }

    /**
     * @since 0.1.0
     */
    public static function mask(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false || $at === 0) {
            return '***';
        }

        return substr($email, 0, 1) . '***' . substr($email, $at);
    }

    /**
     * An error message short enough for the log, cut on a character boundary.
     */
    protected function clip(string $error): string
    {
        return mb_strlen($error) > self::ERROR_LIMIT ? mb_substr($error, 0, self::ERROR_LIMIT - 1) . '…' : $error;
    }

    /**
     * Report an internal error to the plugin log (off unless the site switches it on with `MAZE_SMTP_LOG`).
     */
    protected function report(\Throwable $e): void
    {
        if ($this->logger->isEnabled()) {
            $this->logger->error('Delivery lifecycle error: ' . $e->getMessage(), ['exception' => $e]);
        }
    }
}
