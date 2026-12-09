<?php
/**
 * Brevo API transport and sandbox connection check.
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Transports;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\Api\BrevoSender;
use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Mail\TransportResult;
use MazeSmtp\Models\Connection;
use MazeSmtp\Support\Secrets;
use MazeSmtp\Support\Text;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use Throwable;

final class BrevoTransport implements Transport, ConnectionCheck
{
    public const MAILER = 'brevo';

    private const KEY_CONSTANT = 'BREVO_API_KEY';

    private const MAX_RECIPIENTS_WITH_ATTACHMENTS = 99;

    private const ATTACHMENT_EXTENSIONS = [
        'xlsx', 'xls', 'ods', 'docx', 'docm', 'doc', 'csv', 'pdf', 'txt', 'gif', 'jpg', 'jpeg', 'png', 'tif',
        'tiff', 'rtf', 'bmp', 'cgm', 'css', 'shtml', 'html', 'htm', 'zip', 'xml', 'ppt', 'pptx', 'tar',
        'ez', 'ics', 'mobi', 'msg', 'pub', 'eps', 'odt', 'mp3', 'm4a', 'm4v', 'wma', 'ogg', 'flac',
        'wav', 'aif', 'aifc', 'aiff', 'mp4', 'mov', 'avi', 'mkv', 'mpeg', 'mpg', 'wmv', 'pkpass', 'xlsm',
    ];

    private const RESERVED_HEADERS = [
        'apparently-to', 'authentication-results', 'auto-submitted', 'bcc', 'cc', 'comments', 'date', 'delivered-to',
        'disposition-notification-to', 'dkim-signature', 'feedback-id', 'from', 'idempotencykey', 'idempotency-key',
        'in-reply-to', 'keywords', 'message-id', 'mime-version', 'organization', 'precedence', 'received', 'received-spf',
        'references', 'reply-to', 'return-path', 'sender', 'subject', 'to', 'x-mailer', 'x-original-to',
    ];

    public function __construct(private Secrets $secrets, private BrevoSender $sender)
    {
    }

    public function mailer(): string
    {
        return self::MAILER;
    }

    public function problem(Connection $connection): ?string
    {
        return $this->apiKey($connection) === null
            ? __('The Brevo API key is missing, invalid, or can no longer be read. Check the key and enter it again.', 'maze-smtp')
            : null;
    }

    public function normalize(array $input, array $current): array
    {
        $errors = [];
        $stored = is_string($current['api_key'] ?? null) && $current['api_key'] !== '' ? $current['api_key'] : null;
        $value  = $input['api_key'] ?? '';
        $key    = is_string($value) ? trim($value) : null;

        if ($this->secrets->constant(self::KEY_CONSTANT) === null) {
            if ($key === '' && $stored === null) {
                $errors['settings.api_key'][] = __('Enter the Brevo API key.', 'maze-smtp');
            } elseif ($key !== '') {
                if ($key === null || !$this->validKey($key)) {
                    $errors['settings.api_key'][] = __('Copy the Brevo API key without spaces.', 'maze-smtp');
                } elseif (!$this->secrets->canEncrypt()) {
                    $errors['settings.api_key'][] = __('Set a random MAZE_SMTP_SECRET_KEY (at least 32 characters) or unique WordPress keys and salts in wp-config.php before saving credentials.', 'maze-smtp');
                } else {
                    $stored = $this->secrets->encrypt($key);
                }
            }
        }

        return ['settings' => ['api_key' => $stored], 'errors' => $errors];
    }

    public function publicSettings(Connection $connection): array
    {
        return [
            'has_api_key'      => is_string($connection->setting('api_key')) && $connection->setting('api_key') !== '',
            'api_key_constant' => $this->secrets->constant(self::KEY_CONSTANT) !== null,
        ];
    }

    public function configure(PHPMailer $mailer, Connection $connection): void
    {
        $mailer->isSMTP();
        // PHPMailer treats the string '0' as an empty body during MIME preparation.
        $mailer->AllowEmpty = $mailer->AllowEmpty || $mailer->Body === '0';
    }

    public function send(PHPMailer $mailer, Connection $connection): TransportResult
    {
        $key = $this->apiKey($connection);
        if ($key === null) {
            return TransportResult::failed(FailureClass::Config, (string) $this->problem($connection));
        }

        $html = in_array($mailer->ContentType, [PHPMailer::CONTENT_TYPE_TEXT_HTML, PHPMailer::CONTENT_TYPE_MULTIPART_ALTERNATIVE], true)
            || $mailer->alternativeExists();
        $allowEmpty = $mailer->AllowEmpty;
        $this->configure($mailer, $connection);

        try {
            $files = $this->attachments($mailer);
            if ($files instanceof TransportResult) {
                return $files;
            }

            [$attachments, $embedded] = $files;
            if ($embedded > 0) {
                // MIME preparation must not read an image that the API cannot send.
                $mailer->clearAttachments();
                foreach ($attachments as $file) {
                    $mailer->addStringAttachment($file['bytes'], $file['name'], $file['encoding'], $file['type'], $file['disposition']);
                }
            }

            try {
                $prepared = $mailer->preSend();
            } catch (PHPMailerException) {
                $prepared = false;
            }
            // PHPMailer resolves pending internationalized addresses while preparing a message.
            if ($mailer->getToAddresses() === []) {
                return TransportResult::failed(FailureClass::RecipientRejected, __('Brevo needs a To address. Add one, then send again.', 'maze-smtp'));
            }
            if (!$prepared) {
                return TransportResult::failed(FailureClass::ContentRejected, __('The email could not be prepared for Brevo.', 'maze-smtp'));
            }

            $recipientCount = count($mailer->getToAddresses()) + count($mailer->getCcAddresses()) + count($mailer->getBccAddresses());
            if ($attachments !== [] && $recipientCount > self::MAX_RECIPIENTS_WITH_ATTACHMENTS) {
                return TransportResult::failed(FailureClass::ContentRejected, sprintf(
                    /* translators: %d: maximum recipients for a Brevo API message with attachments. */
                    __('Brevo allows at most %d recipients across To, Cc and Bcc when an email has attachments.', 'maze-smtp'),
                    self::MAX_RECIPIENTS_WITH_ATTACHMENTS,
                ));
            }

            $request = $this->message($mailer, $html);
        } catch (Throwable) {
            return TransportResult::failed(FailureClass::ContentRejected, __('The email could not be prepared for Brevo.', 'maze-smtp'));
        } finally {
            $mailer->AllowEmpty = $allowEmpty;
            $mailer->isMail();
        }

        if ($attachments !== []) {
            $request['attachment'] = array_map(static fn (array $file): array => [
                'name' => $file['name'],
                'content' => base64_encode($file['bytes']),
            ], $attachments);
        }

        $details = $embedded > 0 ? sprintf(
            /* translators: %d: number of embedded images omitted from the email. */
            __('Embedded images omitted by Brevo API: %d.', 'maze-smtp'),
            $embedded,
        ) : '';

        return $this->sender->send($key, $request, $details);
    }

    public function check(Connection $connection): array
    {
        $key = $this->apiKey($connection);
        if ($key === null) {
            return ['ok' => false, 'message' => (string) $this->problem($connection), 'failure' => FailureClass::Config];
        }

        $result = $this->sender->send($key, [
            'sender'      => ['email' => (string) $connection->from_email],
            'to'          => [['email' => 'recipient@example.com']],
            'subject'     => 'MazeSMTP Brevo connection check',
            'htmlContent' => '<p>MazeSMTP sandbox request.</p>',
            'headers'     => ['X-Sib-Sandbox' => 'drop'],
        ]);

        $message = match (true) {
            $result->ok => __('Brevo accepted the sandbox request. Send a test email to check delivery.', 'maze-smtp'),
            $result->failure === FailureClass::OutcomeUnknown => __('Brevo did not confirm the sandbox check. Check connectivity and try the connection check again.', 'maze-smtp'),
            default => $result->error,
        };

        return [
            'ok'      => $result->ok,
            'message' => $message,
            'failure' => $result->failure,
        ];
    }

    /** @return array<string, mixed> */
    private function message(PHPMailer $mailer, bool $html): array
    {
        $request = [
            'sender'  => $this->address($mailer->From, $mailer->FromName, $mailer),
            'subject' => $this->utf8($mailer->Subject, $mailer),
        ];

        foreach (['to' => $mailer->getToAddresses(), 'cc' => $mailer->getCcAddresses(), 'bcc' => $mailer->getBccAddresses()] as $field => $addresses) {
            if ($addresses !== []) {
                $request[$field] = array_values(array_map(fn (array $pair): array => $this->address($pair[0], $pair[1], $mailer), $addresses));
            }
        }

        foreach ($mailer->getReplyToAddresses() as $pair) {
            $request['replyTo'] = $this->address($pair[0], $pair[1], $mailer);
            break;
        }

        $body = $this->utf8($mailer->Body, $mailer);
        if ($html) {
            $request['htmlContent'] = $body;
            if ($mailer->AltBody !== '') {
                $request['textContent'] = $this->utf8($mailer->AltBody, $mailer);
            }
        } else {
            // Provisional companion pending a live comparison of Brevo's plaintext MIME output.
            $request['textContent'] = $body;
            $request['htmlContent'] = '<html><body><pre style="white-space: pre-wrap">'
                . htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre></body></html>';
        }

        $headers = $this->headers($mailer);
        if ($headers !== []) {
            $request['headers'] = $headers;
        }

        return $request;
    }

    /** @return array{email: string, name?: string} */
    private function address(string $email, string $name, PHPMailer $mailer): array
    {
        return $name === '' ? ['email' => $email] : ['email' => $email, 'name' => $this->utf8($name, $mailer)];
    }

    /** @return array{list<array{name: string, bytes: string, encoding: string, type: string, disposition: string}>, int}|TransportResult */
    private function attachments(PHPMailer $mailer): array|TransportResult
    {
        $files    = [];
        $embedded = 0;
        foreach ($mailer->getAttachments() as $attachment) {
            if ($attachment[6] === 'inline') {
                $embedded++;
                continue;
            }

            $name = $this->utf8((string) $attachment[2], $mailer);
            $fileName = basename(str_replace('\\', '/', $name));
            if ($fileName !== $name || preg_match('/[\x00-\x1f\x7f]/', $name) === 1
                || !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::ATTACHMENT_EXTENSIONS, true)
            ) {
                return TransportResult::failed(FailureClass::ContentRejected, sprintf(
                    /* translators: %s: attachment filename. */
                    __('Brevo does not accept the attachment filename “%s”.', 'maze-smtp'),
                    sanitize_text_field($fileName),
                ));
            }

            $source = (string) $attachment[0];
            $bytes  = $attachment[5] ? $source : (is_file($source) ? @file_get_contents($source) : false);
            if ($bytes === false) {
                return self::missingAttachment($name);
            }

            $files[] = [
                'name'        => $name,
                'bytes'       => $bytes,
                'encoding'    => (string) $attachment[3],
                'type'        => (string) $attachment[4],
                'disposition' => (string) $attachment[6],
            ];
        }

        return [$files, $embedded];
    }

    public static function missingAttachment(string $name): TransportResult
    {
        return TransportResult::failed(FailureClass::AttachmentMissing, sprintf(
            /* translators: %s: attachment filename. */
            __('The attachment “%s” could not be read, so the email was not sent to Brevo.', 'maze-smtp'),
            sanitize_text_field(basename(str_replace('\\', '/', $name))),
        ));
    }

    /** @return array<string, string> */
    private function headers(PHPMailer $mailer): array
    {
        $allowed = apply_filters('maze_smtp_brevo_allowed_headers', []);
        if (
            !is_array($allowed)
            || ($allowed !== [] && array_keys($allowed) !== range(0, count($allowed) - 1))
            || count(array_filter($allowed, 'is_string')) !== count($allowed)
        ) {
            return [];
        }

        $allowed = array_map('strtolower', $allowed);
        $headers = [];
        foreach ($mailer->getCustomHeaders() as [$name, $value]) {
            $lower = strtolower($name);
            if (!in_array($lower, $allowed, true) || in_array($lower, self::RESERVED_HEADERS, true)
                || preg_match('/\A(?:arc-|content-|list-|resent-|x-sib-|x-mailin-|x-brevo-)/', $lower) === 1
                || preg_match('/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/', $lower) !== 1
                || preg_match('/[\x00-\x1f\x7f]/', $value) === 1
            ) {
                continue;
            }

            $headers[ucwords($lower, '-')] ??= $this->utf8($value, $mailer);
        }

        return $headers;
    }

    private function utf8(string $text, PHPMailer $mailer): string
    {
        return Text::toUtf8($text, (string) $mailer->CharSet);
    }

    private function apiKey(Connection $connection): ?string
    {
        $stored = $connection->setting('api_key');
        $key = $this->secrets->constant(self::KEY_CONSTANT) ?? $this->secrets->decrypt(is_string($stored) ? $stored : null);

        return $key !== null && $this->validKey($key) ? $key : null;
    }

    private function validKey(string $key): bool
    {
        return preg_match('/\A[!-~]{1,255}\z/', $key) === 1;
    }
}
