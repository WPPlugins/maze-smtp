<?php
/**
 * Elastic Email API transport (v4 transactional send).
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Transports;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\Api\ElasticEmailSender;
use MazeSmtp\Mail\AttemptContext;
use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Mail\TransportResult;
use MazeSmtp\Models\Connection;
use MazeSmtp\Support\Secrets;
use MazeSmtp\Support\Text;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Sends through the Elastic Email v4 API. PHPMailer builds and validates the message; this transport maps its parts to
 * Elastic's JSON fields. The API cannot carry an embedded image (a `cid:` part): such an image is not sent, and the
 * attempt's details say so. The SMTP preset carries them, and the docs tell the user to use it for those messages.
 *
 * Settings: `api_key` (encrypted with {@see Secrets}), `pool_name` and `channel_name` (optional, plain). The constant
 * `MAZE_SMTP_ELASTIC_EMAIL_API_KEY`, when `wp-config.php` defines it, is the key of every Elastic Email API connection:
 * it wins, and a stored key is kept, so removing the constant restores it.
 *
 * Tracking is always sent as off. A missing field would take the account's default, which could turn tracking on.
 *
 * @since 1.5.0
 */
class ElasticEmailTransport implements Transport, ConnectionCheck, IdempotentTransport
{
    /** The `wp-config.php` constant name, without the `MAZE_SMTP_` prefix that {@see Secrets::constant()} adds. */
    public const KEY_CONSTANT = 'ELASTIC_EMAIL_API_KEY';

    /** The longest pool or channel name. */
    public const NAME_LIMIT = 255;

    public function __construct(
        protected Secrets $secrets,
        protected ElasticEmailSender $sender,
        protected AttemptContext $attempts,
    ) {
    }

    public function mailer(): string
    {
        return 'elastic_email';
    }

    public function problem(Connection $connection): ?string
    {
        if ($this->apiKey($connection) === null) {
            return __('The Elastic Email API key is missing or can no longer be read (the site\'s security keys changed). Copy the key from the Elastic Email dashboard and enter it again.', 'maze-smtp');
        }

        return null;
    }

    public function normalize(array $input, array $current): array
    {
        $errors = [];

        $currentKey = is_string($current['api_key'] ?? null) && $current['api_key'] !== '' ? $current['api_key'] : null;
        $typedKey   = trim((string) ($input['api_key'] ?? ''));
        $stored     = $currentKey;

        // A defined constant is the key in use, so nothing typed is stored. An empty field keeps the stored key.
        if ($this->secrets->constant(self::KEY_CONSTANT) === null) {
            if ($typedKey !== '') {
                if (preg_match('/\s/', $typedKey) === 1 || strlen($typedKey) < 16 || strlen($typedKey) > 255) {
                    $errors['settings.api_key'][] = __('That does not look like an Elastic Email API key. Copy it again from the Elastic Email dashboard, with no spaces.', 'maze-smtp');
                } elseif (!$this->secrets->canEncrypt()) {
                    $errors['settings.api_key'][] = __('Set a random MAZE_SMTP_SECRET_KEY (at least 32 characters) or unique WordPress keys and salts in wp-config.php before saving credentials.', 'maze-smtp');
                } else {
                    $stored = $this->secrets->encrypt($typedKey);
                }
            } elseif ($currentKey === null) {
                $errors['settings.api_key'][] = __('Enter the API key.', 'maze-smtp');
            }
        }

        $pool    = trim((string) ($input['pool_name'] ?? ''));
        $channel = trim((string) ($input['channel_name'] ?? ''));
        foreach (['settings.pool_name' => $pool, 'settings.channel_name' => $channel] as $field => $value) {
            if (mb_strlen($value) > self::NAME_LIMIT || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                $errors[$field][] = __('Use at most 255 characters, without line breaks. Leave it empty for the account default.', 'maze-smtp');
            }
        }

        return [
            'settings' => [
                'api_key'      => $stored,
                'pool_name'    => $pool,
                'channel_name' => $channel,
            ],
            'errors'   => $errors,
        ];
    }

    public function publicSettings(Connection $connection): array
    {
        return [
            'has_api_key'      => is_string($connection->setting('api_key')) && $connection->setting('api_key') !== '',
            'api_key_constant' => $this->secrets->constant(self::KEY_CONSTANT) !== null,
            'pool_name'        => $this->plainSetting($connection, 'pool_name'),
            'channel_name'     => $this->plainSetting($connection, 'channel_name'),
        ];
    }

    public function configure(PHPMailer $mailer, Connection $connection): void
    {
        // The message is built as for SMTP, so PHPMailer validates it the same way. PHPMailer never sends it.
        $mailer->isSMTP();
    }

    public function send(PHPMailer $mailer, Connection $connection): TransportResult
    {
        $apiKey = $this->apiKey($connection);
        if ($apiKey === null) {
            // Checked before configure(); the shared mailer still ends in PHP mail mode, as on every other path.
            $mailer->isMail();

            return TransportResult::failed(FailureClass::Config, (string) $this->problem($connection));
        }

        $this->configure($mailer, $connection);
        // PHPMailer rewrites ContentType while it builds the message, so the body type is read before preSend(). PHPMailer
        // writes an alternative body as HTML plus plain text, whatever ContentType said, so an alternative body is HTML too.
        $html = in_array((string) $mailer->ContentType, [PHPMailer::CONTENT_TYPE_TEXT_HTML, PHPMailer::CONTENT_TYPE_MULTIPART_ALTERNATIVE], true)
            || $mailer->alternativeExists();

        try {
            if ($mailer->preSend() !== true) {
                return TransportResult::failed(FailureClass::ContentRejected, trim($mailer->ErrorInfo) !== '' ? trim($mailer->ErrorInfo) : __('The message could not be built, so nothing was sent.', 'maze-smtp'));
            }

            $refusal = $this->refusal($mailer);
            if ($refusal !== null) {
                return $refusal;
            }

            $requestResult = $this->request($mailer, $connection, $html);
            if ($requestResult instanceof TransportResult) {
                return $requestResult;
            }
            [$request, $details] = $requestResult;
        } catch (PHPMailerException $e) {
            return TransportResult::failed(FailureClass::ContentRejected, trim($e->getMessage()));
        } finally {
            // The global mailer outlives this attempt; the next build starts from PHP mail as core does.
            $mailer->isMail();
        }

        $body = json_encode($this->utf8Tree($request, $mailer));
        if ($body === false) {
            return TransportResult::failed(FailureClass::ContentRejected, __('The message could not be encoded for Elastic Email, so nothing was sent. Check the message for invalid characters.', 'maze-smtp'), '', $details);
        }

        // The request and its key are saved before it is sent, so a retry sends these exact bytes with the same key. A retry
        // whose API key differs cannot be matched by Elastic Email, so it is not sent.
        try {
            $sent = $this->attempts->request($connection->id, $body, $apiKey);
        } catch (\Throwable) {
            return TransportResult::failed(FailureClass::Unknown, __('MazeSMTP could not save the message before sending it to Elastic Email, so nothing was sent.', 'maze-smtp'), '', $details);
        }

        if ($sent === null) {
            return TransportResult::failed(FailureClass::OutcomeUnknown, __('The Elastic Email API key differs from the one the first attempt used, so Elastic Email cannot match this retry to that send, and nothing was sent. The first attempt may already have been sent: check Elastic Email before you send the message again.', 'maze-smtp'), '', $details);
        }

        try {
            $result = $this->sender->send($apiKey, $sent['key'], $sent['body'], $details);
        } catch (\Throwable $e) {
            // The request may have left before the failure, so the provider is treated as holding the message.
            $result = TransportResult::failed(
                FailureClass::Connection,
                sprintf(
                    /* translators: %s: the transport error, with the key removed. */
                    __('Could not reach Elastic Email: %s', 'maze-smtp'),
                    str_replace($apiKey, ElasticEmailSender::MASK, $e->getMessage()),
                ),
                '',
                $details,
            );
        }

        $this->attempts->settle(!$result->ok && $this->holdsAfter($result->failure ?? FailureClass::Unknown, $result->code));

        return $result;
    }

    /**
     * Whether a failed request may have reached Elastic Email, so the message stays on this connection. A timeout, an
     * internal error and a server error other than 503 may have. A refusal (a key, a rate limit, a size) and a 503 "not
     * ready" did not run the request, so the fallback may take the message.
     *
     * @since 1.5.0
     */
    public function holdsAfter(FailureClass $failure, string $code): bool
    {
        return match ($failure) {
            FailureClass::Connection, FailureClass::Unknown, FailureClass::OutcomeUnknown => true,
            FailureClass::Server => $code !== '503',
            default => false,
        };
    }

    /**
     * @since 1.5.0
     */
    public function keyLifetime(): int
    {
        return ElasticEmailSender::KEY_LIFETIME;
    }

    /**
     * Ask Elastic Email whether the saved key can read the account. Sends no mail. Used by the connection check.
     *
     * @since 1.5.0
     * @return array{ok: bool, message: string, failure: ?FailureClass}
     */
    public function check(Connection $connection): array
    {
        $apiKey = $this->apiKey($connection);
        if ($apiKey === null) {
            return ['ok' => false, 'message' => (string) $this->problem($connection), 'failure' => FailureClass::Config];
        }

        return $this->sender->check($apiKey);
    }

    /**
     * What the API cannot send, decided before the request: no To address, or an attachment that is no longer readable.
     *
     * @since 1.5.0
     */
    protected function refusal(PHPMailer $mailer): ?TransportResult
    {
        if ($mailer->getToAddresses() === []) {
            return TransportResult::failed(FailureClass::RecipientRejected, __('Elastic Email needs a To address. Add one, then send again.', 'maze-smtp'));
        }

        foreach ($mailer->getAttachments() as $attachment) {
            if (($attachment[6] ?? '') === 'inline' || (bool) ($attachment[5] ?? false)) {
                continue;
            }
            if (!is_readable((string) $attachment[0])) {
                /* translators: %s: the attachment file name. */
                return TransportResult::failed(FailureClass::AttachmentMissing, sprintf(__('The attachment %s is no longer on the server, so nothing was sent.', 'maze-smtp'), basename((string) $attachment[0])));
            }
        }

        return null;
    }

    /**
     * Elastic Email's request body for the built message, and the lines the log keeps about it. Built from the message's
     * parts only, so a retry of the same stored message builds the same body.
     *
     * @return array{0: array<string, mixed>, 1: string}|TransportResult
     */
    protected function request(PHPMailer $mailer, Connection $connection, bool $html): array|TransportResult
    {
        $to  = $this->plainAddresses($mailer->getToAddresses());
        $cc  = $this->plainAddresses($mailer->getCcAddresses());
        $bcc = $this->plainAddresses($mailer->getBccAddresses());

        $attachmentResult = $this->attachments($mailer);
        if ($attachmentResult instanceof TransportResult) {
            return $attachmentResult;
        }
        [$attachments, $embedded] = $attachmentResult;

        $headers = [];
        foreach ($mailer->getCustomHeaders() as $header) {
            $headers[(string) $header[0]] = (string) $header[1];
        }

        $content = ['From' => $this->formatted((string) $mailer->From, (string) $mailer->FromName)];

        $replyTo = $this->replyTo($mailer);
        if ($replyTo !== '') {
            $content['ReplyTo'] = $replyTo;
        }

        $content += [
            'Subject'     => (string) $mailer->Subject,
            'Body'        => $this->bodyParts($mailer, $html),
            'Attachments' => $attachments,
            'Headers'     => $headers === [] ? (object) [] : $headers,
        ];

        $options = ['TrackOpens' => false, 'TrackClicks' => false];
        $pool    = $this->plainSetting($connection, 'pool_name');
        $channel = $this->plainSetting($connection, 'channel_name');
        if ($pool !== '') {
            $options['PoolName'] = $pool;
        }
        if ($channel !== '') {
            $options['ChannelName'] = $channel;
        }

        $request = [
            'Recipients' => ['To' => $to, 'CC' => $cc, 'BCC' => $bcc],
            'Content'    => $content,
            'Options'    => $options,
        ];

        $recipientCount = count($to) + count($cc) + count($bcc);
        $recipientLabel = sprintf(
            /* translators: %d is the number of recipients of the message. */
            __('Recipients: %d', 'maze-smtp'),
            $recipientCount,
        );
        $details = sprintf("POST /v4%s\n%s", ElasticEmailSender::SEND_PATH, $recipientLabel);
        if ($embedded > 0) {
            /* translators: %d: the number of embedded images not sent by the Elastic Email API. */
            $details .= "\n" . sprintf(__('Embedded images not sent: %d. The Elastic Email API cannot carry them. Send this message through the SMTP connection to include them.', 'maze-smtp'), $embedded);
        }

        return [$request, $details];
    }

    /**
     * The HTML and plain-text parts. An embedded image is not a part: it is counted by {@see attachments()}.
     *
     * @return list<array{ContentType: string, Content: string, Charset: string}>
     */
    protected function bodyParts(PHPMailer $mailer, bool $html): array
    {
        // The parts are labelled UTF-8 because the request is converted to UTF-8 as a whole (see utf8Tree()).
        $charset = 'utf-8';

        if (!$html) {
            return [['ContentType' => 'PlainText', 'Content' => (string) $mailer->Body, 'Charset' => $charset]];
        }

        $parts = [['ContentType' => 'HTML', 'Content' => (string) $mailer->Body, 'Charset' => $charset]];
        if ((string) $mailer->AltBody !== '') {
            $parts[] = ['ContentType' => 'PlainText', 'Content' => (string) $mailer->AltBody, 'Charset' => $charset];
        }

        return $parts;
    }

    /**
     * Every string of the request, converted to UTF-8 once, so JSON encoding never meets another character set. PHPMailer's
     * own CharSet decides the source (its default is ISO-8859-1); the names, the headers and the parts are all covered.
     *
     * @since 1.5.0
     */
    protected function utf8Tree(mixed $value, PHPMailer $mailer): mixed
    {
        if (is_string($value)) {
            return $this->utf8($value, $mailer);
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->utf8Tree($item, $mailer);
            }
        }

        return $value;
    }

    /**
     * The text in UTF-8, converted from the message's own character set. A set the server cannot convert is left as it is,
     * and the JSON encoding then refuses it with a clear message.
     *
     * @since 1.5.0
     */
    protected function utf8(string $text, PHPMailer $mailer): string
    {
        $charset = strtolower(trim((string) $mailer->CharSet));
        if ($charset === '' || $charset === 'utf-8' || $charset === 'us-ascii') {
            return $text;
        }

        return Text::toUtf8($text, $charset);
    }

    /**
     * Read one attachment after PHPMailer has built the message. The file may disappear after the earlier readability
     * check, so callers must handle a failed read before saving or sending the request.
     */
    protected function readAttachment(string $path): string|false
    {
        return @file_get_contents($path);
    }

    /**
     * The file and string attachments as base64, and the number of embedded images left out.
     *
     * @return array{0: list<array{BinaryContent: string, Name: string, ContentType: string, Size: int}>, 1: int}|TransportResult
     */
    protected function attachments(PHPMailer $mailer): array|TransportResult
    {
        $attachments = [];
        $embedded    = 0;

        foreach ($mailer->getAttachments() as $attachment) {
            if (($attachment[6] ?? '') === 'inline') {
                $embedded++;

                continue;
            }

            $isString = (bool) ($attachment[5] ?? false);
            $data     = $isString ? (string) $attachment[0] : $this->readAttachment((string) $attachment[0]);
            if ($data === false) {
                $name = basename((string) ($attachment[2] ?? $attachment[0]));

                return TransportResult::failed(
                    FailureClass::AttachmentMissing,
                    sprintf(
                        /* translators: %s: the attachment file name. */
                        __('The attachment %s is no longer on the server, so nothing was sent.', 'maze-smtp'),
                        $name,
                    ),
                );
            }

            $attachments[] = [
                'BinaryContent' => base64_encode($data),
                // Index 2 is the name the message gives the file; index 1 is the file's own base name.
                'Name'          => (string) $attachment[2],
                'ContentType'   => (string) $attachment[4],
                'Size'          => strlen($data),
            ];
        }

        return [$attachments, $embedded];
    }

    /**
     * The first Reply-To address, as "Name <address>" when it has a name.
     */
    protected function replyTo(PHPMailer $mailer): string
    {
        foreach ($mailer->getReplyToAddresses() as $pair) {
            return $this->formatted((string) ($pair[0] ?? ''), (string) ($pair[1] ?? ''));
        }

        return '';
    }

    /**
     * An address with its display name, as Elastic Email reads it ("Name <address>"). The name is quoted when it has
     * characters that a bare name cannot carry.
     */
    protected function formatted(string $address, string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return $address;
        }

        $display = preg_match('/[^\p{L}\p{N} ._\'-]/u', $name) === 1
            ? '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $name) . '"'
            : $name;

        return $display . ' <' . $address . '>';
    }

    /**
     * The addresses of a PHPMailer recipient list, each once, as given. Elastic Email takes the bare addresses for the
     * recipients.
     *
     * @param array<int|string, array{0: string, 1: string}> $pairs
     * @return list<string>
     */
    protected function plainAddresses(array $pairs): array
    {
        $seen      = [];
        $addresses = [];

        foreach ($pairs as $pair) {
            $address = (string) ($pair[0] ?? '');
            $key     = strtolower($address);

            if ($address === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key]  = true;
            $addresses[] = $address;
        }

        return $addresses;
    }

    /**
     * The key in use: the constant when defined, else the stored key. `null` when there is none or it cannot be read.
     */
    protected function apiKey(Connection $connection): ?string
    {
        $constant = $this->secrets->constant(self::KEY_CONSTANT);
        if ($constant !== null) {
            return $constant;
        }

        $plain = $this->secrets->decrypt(is_string($connection->setting('api_key')) ? $connection->setting('api_key') : null);

        return $plain === null || $plain === '' ? null : $plain;
    }

    /**
     * A plain optional setting, trimmed; empty when it is not set.
     */
    protected function plainSetting(Connection $connection, string $key): string
    {
        $value = $connection->setting($key);

        return is_string($value) ? trim($value) : '';
    }
}
