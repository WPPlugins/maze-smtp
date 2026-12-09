<?php
/**
 * SendLayer API transport and saved-key check.
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Transports;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Support\Arr;
use MazeSmtp\Mail\Api\SendLayerSender;
use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Mail\TransportResult;
use MazeSmtp\Models\Connection;
use MazeSmtp\Support\Secrets;
use MazeSmtp\Support\Text;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use Throwable;

final class SendLayerTransport implements Transport, ConnectionCheck
{
    public const MAILER = 'sendlayer';

    private const KEY_CONSTANT = 'SENDLAYER_API_KEY';

    private const RECIPIENT_LIMITS = ['To' => 10, 'CC' => 10, 'BCC' => 5];

    private const RESERVED_HEADERS = [
        'apparently-to', 'authentication-results', 'authorization', 'auto-submitted', 'bcc', 'cc', 'date',
        'delivered-to', 'disposition-notification-to', 'dkim-signature', 'feedback-id', 'from', 'idempotency-key',
        'idempotencykey', 'in-reply-to', 'message-id', 'mime-version', 'proxy-authorization', 'received',
        'received-spf', 'references', 'reply-to', 'return-path', 'sender', 'subject', 'to', 'x-api-key',
        'x-mailer', 'x-original-to',
    ];

    public function __construct(private Secrets $secrets, private SendLayerSender $sender)
    {
    }

    public function mailer(): string
    {
        return self::MAILER;
    }

    public function problem(Connection $connection): ?string
    {
        return $this->apiKey($connection) === null
            ? __('The SendLayer API key is missing, invalid, or can no longer be read. Check the key and enter it again.', 'maze-smtp')
            : null;
    }

    public function normalize(array $input, array $current): array
    {
        $stored = $current['api_key'] ?? null;
        $stored = is_string($stored) && $stored !== '' ? $stored : null;
        $value  = $input['api_key'] ?? '';
        $key    = is_string($value) ? trim($value) : null;
        $error  = null;

        if ($this->secrets->constant(self::KEY_CONSTANT) === null) {
            if ($key === '' && $stored === null) {
                $error = __('Enter the SendLayer API key.', 'maze-smtp');
            } elseif ($key !== '') {
                if ($key === null || !$this->validKey($key)) {
                    $error = __('Copy the SendLayer API key without spaces.', 'maze-smtp');
                } elseif (!$this->secrets->canEncrypt()) {
                    $error = __('Set a random MAZE_SMTP_SECRET_KEY (at least 32 characters) or unique WordPress keys and salts in wp-config.php before saving credentials.', 'maze-smtp');
                } else {
                    $stored = $this->secrets->encrypt($key);
                }
            }
        }

        return [
            'settings' => ['api_key' => $stored],
            'errors'   => $error === null ? [] : ['settings.api_key' => [$error]],
        ];
    }

    public function publicSettings(Connection $connection): array
    {
        $stored = $connection->setting('api_key');

        return [
            'has_api_key'      => is_string($stored) && $stored !== '',
            'api_key_constant' => $this->secrets->constant(self::KEY_CONSTANT) !== null,
        ];
    }

    public function configure(PHPMailer $mailer, Connection $connection): void
    {
        $mailer->isSMTP();
        $mailer->AllowEmpty = $mailer->AllowEmpty || $mailer->Body === '0';
    }

    public function check(Connection $connection): array
    {
        $key    = $this->apiKey($connection);
        $result = $key === null
            ? TransportResult::failed(FailureClass::Config, (string) $this->problem($connection))
            : $this->sender->check($key);

        return [
            'ok'      => $result->ok,
            'message' => $result->ok ? $result->details : $result->error,
            'failure' => $result->failure,
        ];
    }

    public function send(PHPMailer $mailer, Connection $connection): TransportResult
    {
        $key = $this->apiKey($connection);
        if ($key === null) {
            return TransportResult::failed(FailureClass::Config, (string) $this->problem($connection));
        }

        $method = $mailer->Mailer;
        $allowEmpty = $mailer->AllowEmpty;
        $this->configure($mailer, $connection);

        try {
            $files = $this->attachments($mailer);
            if ($files instanceof TransportResult) {
                return $files;
            }
            [$attachments, $omitted] = $files;

            $html = in_array($mailer->ContentType, [PHPMailer::CONTENT_TYPE_TEXT_HTML, PHPMailer::CONTENT_TYPE_MULTIPART_ALTERNATIVE], true);
            $body = $this->utf8($mailer->Body, $mailer);
            $alternative = $html ? $this->utf8($mailer->AltBody, $mailer) : '';

            try {
                // PHPMailer resolves queued internationalized addresses during preparation.
                $prepared = $mailer->preSend();
            } catch (PHPMailerException) {
                $prepared = false;
            }
            if ($mailer->getToAddresses() === []) {
                return TransportResult::failed(FailureClass::RecipientRejected, __('SendLayer needs a To address. Add one, then send again.', 'maze-smtp'));
            }
            if (!$prepared) {
                return $this->preparationFailed();
            }

            $groups = ['To' => $mailer->getToAddresses(), 'CC' => $mailer->getCcAddresses(), 'BCC' => $mailer->getBccAddresses()];
            foreach (self::RECIPIENT_LIMITS as $group => $limit) {
                if (count($groups[$group]) > $limit) {
                    return TransportResult::failed(FailureClass::RecipientRejected, __('SendLayer allows up to 10 To, 10 CC and 5 BCC addresses per message.', 'maze-smtp'));
                }
            }

            $request = [
                'From'        => $this->address($mailer->From, $mailer->FromName, $mailer),
                'Subject'     => $this->utf8($mailer->Subject, $mailer),
                'ContentType' => $html ? 'HTML' : 'Text',
                $html ? 'HTMLContent' : 'PlainContent' => $body,
            ];
            if ($html && $alternative !== '') {
                $request['PlainContent'] = $alternative;
            }

            $groups['ReplyTo'] = $mailer->getReplyToAddresses();
            foreach ($groups as $field => $addresses) {
                if ($addresses !== []) {
                    $request[$field] = array_values(array_map(fn (array $pair): array => $this->address($pair[0], $pair[1], $mailer), $addresses));
                }
            }

            $headers = $this->headers($mailer);
            if ($headers !== []) {
                $request['Headers'] = $headers;
            }
            if ($attachments !== []) {
                $request['Attachments'] = $attachments;
            }
        } catch (Throwable) {
            return $this->preparationFailed();
        } finally {
            $mailer->Mailer = $method;
            $mailer->AllowEmpty = $allowEmpty;
        }

        $details = $omitted > 0 ? sprintf(
            /* translators: %d: number of embedded images omitted from the email. */
            __('Embedded images omitted by SendLayer API: %d.', 'maze-smtp'),
            $omitted,
        ) : '';

        return $this->sender->send($key, $request, $details);
    }

    /** @return array{list<array{Content: string, Type: string, Filename: string, Disposition: string}>, int}|TransportResult */
    private function attachments(PHPMailer $mailer): array|TransportResult
    {
        $original = $mailer->getAttachments();
        $files   = [];
        $omitted = 0;

        foreach ($original as $attachment) {
            if ($attachment[6] === 'inline') {
                // Arbitrary WordPress Content-IDs have no verified SendLayer wire representation.
                $omitted++;
                continue;
            }

            $name = $this->utf8((string) $attachment[2], $mailer);
            if ($name === '' || $name !== basename(str_replace('\\', '/', $name))
                || preg_match('/[\x00-\x1f\x7f]/', $name) === 1
            ) {
                return TransportResult::failed(FailureClass::ContentRejected, __('An attachment filename is invalid for SendLayer. Check the filename and try again.', 'maze-smtp'));
            }

            $source = (string) $attachment[0];
            $bytes  = $attachment[5] ? $source : (is_file($source) ? @file_get_contents($source) : false);
            if ($bytes === false) {
                return self::missingAttachment($name);
            }

            $type = (string) $attachment[4];
            $files[] = [
                'Content'     => base64_encode($bytes),
                'Type'        => $type,
                'Filename'    => $name,
                'Disposition' => 'attachment',
            ];
        }

        return [$files, $omitted];
    }

    public static function missingAttachment(string $name): TransportResult
    {
        return TransportResult::failed(FailureClass::AttachmentMissing, sprintf(
            /* translators: %s: attachment filename. */
            __('The attachment “%s” could not be read, so the email was not sent to SendLayer.', 'maze-smtp'),
            sanitize_text_field(basename(str_replace('\\', '/', $name))),
        ));
    }

    private function preparationFailed(): TransportResult
    {
        return TransportResult::failed(FailureClass::ContentRejected, __('The email could not be prepared for SendLayer.', 'maze-smtp'));
    }

    /** @return array{email: string, name?: string} */
    private function address(string $email, string $name, PHPMailer $mailer): array
    {
        return $name === '' ? ['email' => $email] : ['email' => $email, 'name' => $this->utf8($name, $mailer)];
    }

    /** @return array<string, string> */
    private function headers(PHPMailer $mailer): array
    {
        $allowed = apply_filters('maze_smtp_sendlayer_allowed_headers', []);
        if (!is_array($allowed) || !Arr::isList($allowed) || count(array_filter($allowed, 'is_string')) !== count($allowed)) {
            return [];
        }

        $allowed = array_map('strtolower', $allowed);
        $headers = [];
        foreach ($mailer->getCustomHeaders() as [$name, $value]) {
            $lower = strtolower($name);
            if (!in_array($lower, $allowed, true) || in_array($lower, self::RESERVED_HEADERS, true)
                || preg_match('/\A(?:arc-|content-|resent-|x-sendlayer-)/', $lower) === 1
                || preg_match('/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/', $lower) !== 1
                || preg_match('/[\x00-\x1f\x7f]/', $value) === 1
            ) {
                continue;
            }

            $headers[ucwords($lower, '-')] ??= $this->utf8($value, $mailer);
        }

        return $headers;
    }

    private function utf8(string $value, PHPMailer $mailer): string
    {
        return Text::toUtf8($value, (string) $mailer->CharSet);
    }

    private function apiKey(Connection $connection): ?string
    {
        $stored = $connection->setting('api_key');
        $key    = $this->secrets->constant(self::KEY_CONSTANT) ?? $this->secrets->decrypt(is_string($stored) ? $stored : null);

        return $key !== null && $this->validKey($key) ? $key : null;
    }

    private function validKey(string $key): bool
    {
        return preg_match('/\A[!-~]{1,255}\z/', $key) === 1;
    }
}
