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
use MazeSmtp\Mail\Transports\BrevoTransport;
use MazeSmtp\Mail\Transports\IdempotentTransport;
use MazeSmtp\Mail\Transports\SendLayerTransport;
use MazeSmtp\Mail\Transports\TransportRegistry;
use MazeSmtp\Models\Connection;
use MazeSmtp\Models\Message;
use MazeSmtp\Support\Settings;
use MazeSmtp\Support\Text;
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

    /** The longest wait a provider's own Retry-After can set, in seconds. */
    public const RETRY_AFTER_LIMIT = 3600;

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

    /** Whether a transport was called for the message being captured: from then on the provider may hold it. */
    protected bool $dispatched = false;

    /** Whether that transport reported the message as accepted. */
    protected bool $dispatchAccepted = false;

    /** The id of the message the last `wp_mail()` call captured, for a test email to report on. */
    protected ?int $lastCapturedId = null;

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
        protected AttemptContext $attempts,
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
        $this->lastCapturedId     = null;
    }

    /**
     * The id of the message the most recent `wp_mail()` call captured, or `null` when that call was not captured.
     *
     * @since 1.5.0
     */
    public function lastCapturedId(): ?int
    {
        return $this->lastCapturedId;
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

        // A `wp_mail()` call made by a listener of this one has its own dispatch state: restore ours when it returns.
        $outerDispatched = $this->dispatched;
        $outerAccepted   = $this->dispatchAccepted;
        $this->dispatched       = false;
        $this->dispatchAccepted = false;

        try {
            return $this->captureMessage($mail, $source, $forcedConnectionId);
        } finally {
            $this->dispatched       = $outerDispatched;
            $this->dispatchAccepted = $outerAccepted;
        }
    }

    protected function captureMessage(MailMessage $mail, string $source, ?int $forcedConnectionId): ?bool
    {
        // Simulation promises that nothing is sent, so a simulated mail that cannot be logged is refused, not handed back.
        $simulating = $this->simulating();

        try {
            $message = $this->createMessage($mail, $source);
        } catch (\Throwable $e) {
            // The log is unavailable. A live site still sends the mail as it would without us: it is never lost because of the log.
            $this->report($e);

            return $simulating ? false : null;
        }

        $this->lastCapturedId = (int) $message->id;

        try {
            if ($simulating) {
                return $this->simulate($message, $mail, $forcedConnectionId);
            }

            return $this->deliver($message, $mail, $forcedConnectionId);
        } catch (LogWriteException $e) {
            $this->report($e);

            return $this->unrecorded($message, $mail);
        } catch (\Throwable $e) {
            $this->report($e);

            // The message reached its final state and a listener of `wp_mail_succeeded`, `wp_mail_failed` or our own
            // actions threw afterwards: the outcome stands.
            if ($message->isFinal()) {
                return $message->status !== Message::FAILED;
            }

            // A transport was called, so the provider may hold the message. Returning null would hand the same mail back
            // to WordPress for a second send, so the outcome is recorded here instead, whatever the attempt log says.
            if ($this->dispatched) {
                if ($this->dispatchAccepted) {
                    $this->recordAccepted($message, $mail);

                    return true;
                }

                $this->finalFailure($message, $mail, FailureClass::OutcomeUnknown, $this->clip('MazeSMTP hit an internal error after the provider was called: ' . $e->getMessage()));

                return false;
            }

            if ($message->attempt_count > 0) {
                $this->finalFailure($message, $mail, FailureClass::Unknown, $e->getMessage());

                return false;
            }

            $message->update([
                'status'      => Message::FAILED,
                'error_class' => FailureClass::Unknown->value,
                'last_error'  => $this->clip(($simulating
                    ? 'MazeSMTP hit an internal error while simulating, so nothing was sent: '
                    : 'MazeSMTP hit an internal error before sending and handed this message to WordPress: ') . $e->getMessage()),
                'payload'     => null,
            ]);

            return $simulating ? false : null;
        }
    }

    /**
     * Whether simulation is on. A setting that cannot be read counts as off, so a live site keeps sending.
     *
     * @since 1.5.0
     */
    protected function simulating(): bool
    {
        try {
            return $this->settings->bool('simulate');
        } catch (\Throwable) {
            return false;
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
        [$result, $primary, $replay] = $this->attempt($message, $mail, self::KIND_INITIAL, null, $forcedConnectionId);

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

        // A send that may have reached its provider stays on that connection: only its key can stop a second copy.
        $fallback = ProviderKey::ambiguous($message->idempotency_state) ? null : $this->router->fallback([(int) $primary->id]);
        if ($fallback !== null && microtime(true) - $started >= self::INLINE_BUDGET) {
            // The first attempt used up the request's patience: the worker tries the fallback within a minute (also
            // when automatic retries are off, since the fallback is not one of them).
            $this->schedule($message, 0);

            return true;
        }

        if ($fallback !== null) {
            $message->retry_count = 1;
            // The fallback sends the same copy as the first attempt: the envelope does not change with the connection.
            [$result] = $this->attempt($message, $mail, self::KIND_FALLBACK, $fallback, null, [], $replay);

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
        // A retry runs on its own: nothing a previous message left in this request may decide its outcome.
        $this->dispatched       = false;
        $this->dispatchAccepted = false;

        $payload = $message->payload;
        if (!is_array($payload) || $payload === []) {
            $this->finalFailure($message, null, FailureClass::Config, 'The original message is no longer stored, so it cannot be retried.');

            return;
        }

        $mail = MailMessage::fromPayload($payload);
        // The copy made from the first build (see MimeBuilder::snapshot). A message saved before copies existed has none
        // and is built again from its original call.
        $replay = is_array($payload['replay'] ?? null) ? $payload['replay'] : null;

        // A send that may have reached its provider keeps its connection and its key (see ProviderKey), even when the
        // send was interrupted before its result was saved. Any other retry is routed as before.
        $attempts   = $this->attemptsOf($message);
        $connection = null;
        $kind       = self::KIND_RETRY;
        $pinned     = $message->idempotency_connection_id !== null ? $this->connections->find((int) $message->idempotency_connection_id) : null;
        $transport  = $pinned !== null ? $this->transports->get((string) $pinned->mailer) : null;
        $lifetime   = $transport instanceof IdempotentTransport ? $transport->keyLifetime() : 0;
        $plan       = ProviderKey::retryPlan(
            $message->idempotency_state,
            $pinned !== null && $this->connections->isAvailable($pinned),
            $message->idempotency_started_at,
            $lifetime,
            time(),
        );

        // A pinned send replays the request saved before the first attempt, byte for byte, so the files it was built from
        // are not needed again. A message sent from its copy needs no file either. Only a message built again needs each
        // file to be there.
        $replaysSavedRequest = $plan === ProviderKey::PINNED && $transport instanceof IdempotentTransport;

        if ($plan === ProviderKey::UNAVAILABLE) {
            $this->finalFailure($message, $mail, FailureClass::OutcomeUnknown, __('The connection that first sent this message is turned off or was removed. MazeSMTP does not send the message through another connection, because the first attempt may already be with its provider. Check the provider before you send the message again.', 'maze-smtp'));

            return;
        }

        if ($plan === ProviderKey::EXPIRED) {
            /* translators: %d: hours since the provider request was first attempted. */
            $this->finalFailure($message, $mail, FailureClass::OutcomeUnknown, sprintf(__('More than %d hours have passed since the first attempt. The provider no longer matches the message\'s key, so MazeSMTP does not send it again, because the first attempt may already be with the provider. Check the provider before you send the message again.', 'maze-smtp'), intdiv($lifetime, 3600)));

            return;
        }

        if (!$replaysSavedRequest && $replay === null) {
            foreach ($mail->attachments as $path) {
                if (!is_readable($path)) {
                    $this->finalFailure($message, $mail, FailureClass::AttachmentMissing, sprintf('The attachment %s is no longer on the server.', basename($path)));

                    return;
                }
            }

            foreach ($mail->embeds as $path) {
                if (!is_readable($path)) {
                    $this->finalFailure($message, $mail, FailureClass::AttachmentMissing, sprintf('The image %s is no longer on the server, so the message would show a broken image.', basename($path)));

                    return;
                }
            }
        }

        if ($plan === ProviderKey::PINNED) {
            $connection = $pinned;
        } elseif ($attempts !== []) {
            $tried      = array_map(static fn (array $attempt): int => (int) ($attempt['connection_id'] ?? 0), $attempts);
            $connection = $this->router->retry($tried);
            // The first try of the fallback (left to the worker when the first attempt was slow) is labelled as such.
            if ($connection->id > 0 && $this->router->fallback($tried)?->id === $connection->id) {
                $kind = self::KIND_FALLBACK;
            }
        }

        $message->retry_count = $message->retry_count + 1;

        try {
            $omitted = $payload['omitted_attachments'] ?? [];
            // The omitted names are kept even for a copy: API providers refuse a message whose attachment is missing.
            $missing = is_array($omitted) ? array_values(array_filter($omitted, 'is_string')) : [];
            [$result] = $this->attempt($message, $mail, $kind, $connection, null, $missing, $replay);
        } catch (LogWriteException $e) {
            $this->report($e);
            $this->unrecorded($message, $mail);

            return;
        } catch (\Throwable $e) {
            // An internal error counts as a failed retry, so a message that keeps hitting it still runs out of
            // retries instead of looping.
            $this->report($e);
            $result = TransportResult::failed(FailureClass::Unknown, 'MazeSMTP hit an internal error during the retry: ' . $e->getMessage());
        }

        if ($result->ok) {
            try {
                $this->delivered($message, $mail);
            } catch (LogWriteException $e) {
                $this->report($e);
                $this->unrecorded($message, $mail);
            }

            return;
        }

        if (!$result->failure?->isRetryable()) {
            $this->finalFailure($message, $mail, $result->failure ?? FailureClass::Unknown, $result->error, $result->code);

            return;
        }

        try {
            $this->scheduleOrFail($message, $mail, $result);
        } catch (LogWriteException $e) {
            $this->report($e);
            $this->unrecorded($message, $mail);
        }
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

        // A provider's own wait (Retry-After) is never shorter than the ladder, and is capped.
        $delay = self::BACKOFF[$next];
        if ($result->retryAfter !== null) {
            $delay = max($delay, min($result->retryAfter, self::RETRY_AFTER_LIMIT));
        }

        $this->schedule($message, $delay);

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
        $this->mustSave($message, [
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
     * @param list<string> $missing Regular attachment filenames omitted from a build.
     * @param array<string, mixed>|null $replay The copy an earlier attempt of this message made; `null` builds the message.
     * @return array{0: TransportResult, 1: Connection, 2: array<string, mixed>|null} The result, the connection, and the copy this attempt sent.
     * @throws LogWriteException When the dispatch mark or the attempt record cannot be saved.
     */
    protected function attempt(
        Message $message,
        MailMessage $mail,
        string $kind,
        ?Connection $connection,
        ?int $forcedConnectionId = null,
        array $missing = [],
        ?array $replay = null,
    ): array {
        $started = microtime(true);
        $mailer  = null;
        $includeHeaders = true;
        $copy    = $replay;

        try {
            if ($replay !== null) {
                $mailer = $this->builder->restore($replay);
            } else {
                // The first build is kept as a copy, before the identity or the transport can change anything.
                $mailer = $this->builder->build($mail, $missing);
                $copy   = $this->builder->snapshot($mailer);
            }
            $connection ??= $this->firstConnection($mailer, $mail, $forcedConnectionId);
            $this->identity->apply($mailer, $connection);
            $separateMailer = $this->usesStrictPreparation($connection);
            if ($separateMailer) {
                // These transports adapt attachments during preparation. Preserve the hook-produced shared mailer.
                $mailer = clone $mailer;
            }
            $previousMimeId = $separateMailer ? $mailer->getLastMessageID() : null;

            // Saved before the transport can run: a message whose dispatch mark cannot be saved is not sent.
            $this->markDispatch($message, $copy, $replay === null);

            // The message of this attempt is known to the transport for the length of the send (a per-message key).
            $this->attempts->begin($message);
            try {
                $unreadable = $missing[0] ?? null;
                $result = $separateMailer && $unreadable !== null
                    ? $this->missingApiAttachment($connection, $unreadable)
                    : ($this->precheck($mailer, $connection) ?? $this->send($mailer, $connection));
                // A local refusal can leave the previous message's MIME on the shared mailer.
                $includeHeaders = !$separateMailer || $result->ok || $mailer->getLastMessageID() !== $previousMimeId;
            } finally {
                $this->attempts->end();
            }
        } catch (BuildException $e) {
            $connection ??= $this->connections->primary();
            $result = TransportResult::failed($e->failure, $e->getMessage(), $e->failureCode);
        }

        $this->recordEnvelope($message, $mailer, $includeHeaders);
        $this->recordAttempt($message, $connection, $kind, $result, $started);

        return [$result, $connection, $copy];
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

        $this->dispatched       = true;
        $this->dispatchAccepted = false;

        try {
            $result = $transport->send($mailer, $connection);
        } catch (\Throwable $e) {
            $this->report($e);

            // The transport may have handed the message over before it failed. Its outcome is unknown, so it is neither
            // retried nor sent again through another connection.
            return TransportResult::failed(FailureClass::OutcomeUnknown, 'The transport stopped with an internal error: ' . $e->getMessage());
        }

        $this->dispatchAccepted = $result->ok;

        return $result;
    }

    /**
     * The provider accepted the message, but recording that fact failed afterwards: the outcome stands, and the message is
     * not handed back to WordPress.
     *
     * @since 1.5.0
     */
    protected function recordAccepted(Message $message, MailMessage $mail): void
    {
        try {
            $this->delivered($message, $mail);
        } catch (LogWriteException $e) {
            $this->report($e);
            $this->unrecorded($message, $mail);
        } catch (\Throwable $e) {
            $this->report($e);
        }
    }

    /**
     * Save the dispatch mark before a transport can run, with the copy of the built message on a first build. The mark
     * is the claim time: a row marked but still `pending` after the lease means a provider call may have happened.
     *
     * @since 1.5.0
     * @param array<string, mixed>|null $copy
     * @throws LogWriteException When the mark cannot be saved, so the transport is not called.
     */
    protected function markDispatch(Message $message, ?array $copy, bool $store): void
    {
        $fields = ['claimed_at' => gmdate('Y-m-d H:i:s')];
        if ($store && $copy !== null) {
            $payload           = is_array($message->payload) ? $message->payload : [];
            $payload['replay'] = $copy;
            $fields['payload'] = $payload;
        }

        $this->dispatchAccepted = false;
        $this->mustSave($message, $fields);
    }

    /**
     * Save fields a send depends on. A refused or failed write raises {@see LogWriteException}, so no caller takes a state
     * that was not saved for one that was.
     *
     * @since 1.5.0
     * @param array<string, mixed> $fields
     * @throws LogWriteException
     */
    protected function mustSave(Message $message, array $fields): void
    {
        try {
            $saved = $message->update($fields);
        } catch (\Throwable $e) {
            throw new LogWriteException('MazeSMTP could not save the message row: ' . $e->getMessage(), 0, $e); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text is for the plugin log; renderers escape it at the output boundary.
        }

        if ($saved === false) {
            throw new LogWriteException('MazeSMTP could not save the message row.');
        }
    }

    /**
     * A write a send depends on was refused. When a transport was called, the provider may hold the message: it is recorded
     * as outcome unknown, and WordPress gets `true`, so core does not send it again. When no transport was called, the
     * message is marked failed and WordPress gets `false`, so it is not sent. Both modes, simulation included.
     *
     * @since 1.5.0
     */
    protected function unrecorded(Message $message, MailMessage $mail): bool
    {
        try {
            if ($this->dispatched) {
                $this->finalFailure($message, $mail, FailureClass::OutcomeUnknown, $this->dispatchAccepted
                    ? __('The provider accepted the message, but MazeSMTP could not save that. The message is marked failed and is not sent again. Check the provider before you send the message again.', 'maze-smtp')
                    : __('MazeSMTP could not save the outcome of a send that may already have reached the provider. The message is marked failed and is not sent again. Check the provider before you send the message again.', 'maze-smtp'));

                return true;
            }

            $this->finalFailure($message, $mail, FailureClass::Unknown, __('MazeSMTP could not save this message before sending it, so it was not sent. The message is marked failed.', 'maze-smtp'));

            return false;
        } catch (\Throwable $e) {
            $this->report($e);

            return $this->dispatched;
        }
    }

    /**
     * Decide a message the worker found abandoned: its request stopped after the message was marked for sending, so a
     * provider call may have happened. A message whose provider key can be replayed under the same key goes back in line:
     * the provider matches the key, so a replay is not a second copy. Any other message is marked failed and is not sent
     * again, because a second send would be a duplicate the log cannot see.
     *
     * @since 1.5.0
     */
    public function abandoned(Message $message): void
    {
        $pinned    = $message->idempotency_connection_id !== null ? $this->connections->find((int) $message->idempotency_connection_id) : null;
        $transport = $pinned !== null ? $this->transports->get((string) $pinned->mailer) : null;
        $lifetime  = $transport instanceof IdempotentTransport ? $transport->keyLifetime() : 0;
        $plan      = ProviderKey::retryPlan(
            $message->idempotency_state,
            $pinned !== null && $this->connections->isAvailable($pinned),
            $message->idempotency_started_at,
            $lifetime,
            time(),
        );

        if ($plan === ProviderKey::PINNED) {
            $this->mustSave($message, [
                'status'          => Message::RETRY_SCHEDULED,
                'next_attempt_at' => gmdate('Y-m-d H:i:s'),
                'claimed_at'      => null,
            ]);

            return;
        }

        $this->finalFailure($message, null, FailureClass::OutcomeUnknown, __('MazeSMTP stopped while it was sending this message, so the provider may already have it. The message is marked failed and is not sent again. Check the provider before you send the message again.', 'maze-smtp'));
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

        // These transports require To and check it after PHPMailer resolves queued internationalized addresses.
        if (!$this->usesStrictPreparation($connection) && $this->noRecipientResolves($mailer)) {
            return TransportResult::failed(FailureClass::RecipientRejected, 'The message has no valid recipient address.');
        }

        if ($mailer->Body === '' && $mailer->AltBody === '' && $mailer->getAttachments() === []) {
            return TransportResult::failed(FailureClass::ContentRejected, 'The message body is empty.');
        }

        return null;
    }

    /**
     * PHPMailer queues internationalized addresses until `preSend()` resolves them, so an address such as one with a
     * non-ASCII domain is not in the lists yet. The check therefore runs on a copy that has been prepared, leaving the
     * shared mailer untouched.
     *
     * @since 1.5.0
     */
    private function noRecipientResolves(PHPMailer $mailer): bool
    {
        if ($mailer->getToAddresses() !== [] || $mailer->getCcAddresses() !== [] || $mailer->getBccAddresses() !== []) {
            return false;
        }

        $probe = clone $mailer;
        try {
            $probe->preSend();
        } catch (\Throwable) {
            return true;
        }

        return $probe->getAllRecipientAddresses() === [];
    }

    private function usesStrictPreparation(Connection $connection): bool
    {
        return in_array($connection->mailer, [BrevoTransport::MAILER, SendLayerTransport::MAILER], true);
    }

    private function missingApiAttachment(Connection $connection, string $filename): TransportResult
    {
        return $connection->mailer === SendLayerTransport::MAILER
            ? SendLayerTransport::missingAttachment($filename)
            : BrevoTransport::missingAttachment($filename);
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
        $missing    = [];
        $includeHeaders = true;

        try {
            $mailer     = $this->builder->build($mail, $missing);
            $connection = $this->firstConnection($mailer, $mail, $forcedConnectionId);
            $this->identity->apply($mailer, $connection);
            $separateMailer = $this->usesStrictPreparation($connection);
            if ($separateMailer) {
                $mailer = clone $mailer;
            }
            $includeHeaders = !$separateMailer;
            $unreadable = $missing[0] ?? null;
            if ($separateMailer && $unreadable !== null) {
                $result = $this->missingApiAttachment($connection, $unreadable);
            } else {
                $this->transports->get((string) $connection->mailer)?->configure($mailer, $connection);
                $mailer->preSend();
                $includeHeaders = true;
                $result = TransportResult::delivered('Simulation mode is on: the message was logged and not sent.');
            }
        } catch (\Throwable $e) {
            $connection ??= $this->connections->primary();
            $result = TransportResult::failed(FailureClass::ContentRejected, $e->getMessage());
        }

        $this->recordEnvelope($message, $mailer, $includeHeaders);
        $this->recordAttempt($message, $connection, self::KIND_SIMULATION, $result, $started, 'simulated');

        $this->mustSave($message, $this->finalising([
            'status'      => $result->ok ? Message::SIMULATED : Message::FAILED,
            'error_class' => $result->failure?->value,
            'last_error'  => $result->ok ? null : $result->error,
        ]));

        return $result->ok;
    }

    protected function delivered(Message $message, MailMessage $mail): void
    {
        $this->mustSave($message, $this->finalising([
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
     * Fields every final state writes: the retry payload and the stored provider request go, and the body goes too when
     * body logging is off.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    protected function finalising(array $fields): array
    {
        $fields['payload']             = null;
        $fields['idempotency_request'] = null;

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
        $snapshot    = new MailMessage($mail->to, $mail->subject, $mail->body, $mail->headers, $attachments, array_filter($mail->embeds, 'is_readable'));
        $payload     = $snapshot->toAtts();
        $omitted = [];
        foreach (array_diff_key($mail->attachments, $attachments) as $name => $path) {
            $omitted[] = basename(str_replace('\\', '/', is_string($name) ? $name : $path));
        }
        if ($omitted !== []) {
            // Keep the evidence strict attachment checks need on a later attempt, using filenames only.
            $payload['omitted_attachments'] = $omitted;
        }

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
            'payload'       => $payload,
        ]);
    }

    /**
     * What was actually sent: sender, recipients, content type, the full MIME header block and the body.
     *
     * @since 0.1.0
     */
    protected function recordEnvelope(Message $message, ?PHPMailer $mailer, bool $includeHeaders = true): void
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

        $headers = $includeHeaders ? $this->headersOf($mailer) : '';
        if ($headers !== '') {
            $fields['headers'] = $this->redactor->redactHeaders($headers);
        }

        $this->mustSave($message, $fields);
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
            'details'             => $result->details !== '' ? Text::cutBytes($result->details, self::DETAILS_LIMIT) : null,
            'provider_message_id' => $result->providerMessageId,
            'duration_ms'         => (int) round((microtime(true) - $started) * 1000),
            'created_at'          => gmdate('Y-m-d H:i:s'),
        ];

        $this->mustSave($message, [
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
