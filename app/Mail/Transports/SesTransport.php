<?php
/**
 * Amazon SES API transport.
 *
 * @package MazeSmtp
 * @since   1.4.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Transports;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\Api\SesRegions;
use MazeSmtp\Mail\Api\SesSender;
use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Mail\TransportResult;
use MazeSmtp\Models\Connection;
use MazeSmtp\Support\Secrets;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Sends through the Amazon SES API with an IAM access key. PHPMailer builds the message exactly as for SMTP and the raw
 * MIME is sent, so the logged headers are the bytes Amazon SES received.
 *
 * Settings: `region`, `configuration_set` (optional), `access_key_id` and `secret_access_key` (both encrypted with
 * {@see Secrets}). `MAZE_SMTP_AWS_ACCESS_KEY_ID` and `MAZE_SMTP_AWS_SECRET_ACCESS_KEY`, when `wp-config.php` defines them,
 * are the keys of every SES connection: a defined constant wins, and a stored value is kept, so removing the constant
 * restores it. The SMTP preset of an Amazon SES region is a setting of {@see SmtpTransport}, not this mailer.
 *
 * @since 1.4.0
 */
class SesTransport implements Transport, ConnectionCheck
{
    /** The `wp-config.php` constant names, without the `MAZE_SMTP_` prefix that {@see Secrets::constant()} adds. */
    public const ACCESS_KEY_CONSTANT = 'AWS_ACCESS_KEY_ID';

    public const SECRET_KEY_CONSTANT = 'AWS_SECRET_ACCESS_KEY';

    /** Configuration set names: letters, digits, hyphens and underscores, up to 64 characters. */
    public const CONFIGURATION_SET_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    /** An IAM access key ID: upper-case letters and digits (AKIA... for IAM users). */
    public const ACCESS_KEY_PATTERN = '/^[A-Z0-9]{16,128}$/';

    /** A secret access key: the base64-style alphabet AWS uses, with no spaces. */
    public const SECRET_KEY_PATTERN = '/^[A-Za-z0-9\/+=]{30,128}$/';

    public function __construct(
        protected Secrets $secrets,
        protected SesSender $sender,
    ) {
    }

    public function mailer(): string
    {
        return 'ses';
    }

    public function problem(Connection $connection): ?string
    {
        if (!SesRegions::isApi((string) $connection->setting('region', ''))) {
            return __('Choose the Amazon SES region.', 'maze-smtp');
        }

        $credentials = $this->credentials($connection);
        if ($credentials === null) {
            return __('The Amazon SES access key is missing or can no longer be read (the site\'s security keys changed). Enter it again.', 'maze-smtp');
        }

        return null;
    }

    public function normalize(array $input, array $current): array
    {
        $errors = [];

        $region = (string) ($input['region'] ?? SesRegions::DEFAULT);
        if (!SesRegions::isApi($region)) {
            $errors['settings.region'][] = __('Choose an Amazon SES region from the list.', 'maze-smtp');
        }

        $configurationSet = trim((string) ($input['configuration_set'] ?? ''));
        if ($configurationSet !== '' && !preg_match(self::CONFIGURATION_SET_PATTERN, $configurationSet)) {
            $errors['settings.configuration_set'][] = __('A configuration set name uses letters, digits, hyphens and underscores, up to 64 characters.', 'maze-smtp');
        }

        $accessKeyId = $this->secret(
            'access_key_id',
            self::ACCESS_KEY_CONSTANT,
            trim((string) ($input['access_key_id'] ?? '')),
            $current,
            self::ACCESS_KEY_PATTERN,
            __('That does not look like an access key ID. Copy it again from AWS (IAM users start with AKIA).', 'maze-smtp'),
            __('Enter the access key ID.', 'maze-smtp'),
            $errors,
        );

        $secretKey = $this->secret(
            'secret_access_key',
            self::SECRET_KEY_CONSTANT,
            trim((string) ($input['secret_access_key'] ?? '')),
            $current,
            self::SECRET_KEY_PATTERN,
            __('That does not look like a secret access key. Copy it again from AWS.', 'maze-smtp'),
            __('Enter the secret access key.', 'maze-smtp'),
            $errors,
        );

        return [
            'settings' => [
                'region'            => $region,
                'configuration_set' => $configurationSet,
                'access_key_id'     => $accessKeyId,
                'secret_access_key' => $secretKey,
            ],
            'errors'   => $errors,
        ];
    }

    public function publicSettings(Connection $connection): array
    {
        return [
            'region'                    => (string) $connection->setting('region', SesRegions::DEFAULT),
            'configuration_set'         => (string) $connection->setting('configuration_set', ''),
            'has_access_key_id'         => is_string($connection->setting('access_key_id')) && $connection->setting('access_key_id') !== '',
            'has_secret_access_key'     => is_string($connection->setting('secret_access_key')) && $connection->setting('secret_access_key') !== '',
            'access_key_id_constant'    => $this->secrets->constant(self::ACCESS_KEY_CONSTANT) !== null,
            'secret_access_key_constant' => $this->secrets->constant(self::SECRET_KEY_CONSTANT) !== null,
        ];
    }

    public function configure(PHPMailer $mailer, Connection $connection): void
    {
        // The message is built as for SMTP (CRLF, To and Subject in the header block, no Bcc header). PHPMailer never
        // sends it; this transport posts the result.
        $mailer->isSMTP();
    }

    public function send(PHPMailer $mailer, Connection $connection): TransportResult
    {
        $this->configure($mailer, $connection);

        $credentials = $this->credentials($connection);
        if ($credentials === null) {
            return TransportResult::failed(FailureClass::Config, (string) $this->problem($connection));
        }

        try {
            // PHPMailer returns false instead of throwing when exceptions are off. The MIME of an earlier message would
            // still be on the mailer then, so a failed build stops here and nothing is posted.
            if ($mailer->preSend() !== true) {
                return TransportResult::failed(FailureClass::ContentRejected, trim($mailer->ErrorInfo) !== '' ? trim($mailer->ErrorInfo) : __('The message could not be built, so nothing was sent.', 'maze-smtp'));
            }
            $mime = $mailer->getSentMIMEMessage();
        } catch (PHPMailerException $e) {
            return TransportResult::failed(FailureClass::ContentRejected, trim($e->getMessage()));
        } finally {
            // The global mailer outlives this attempt; the next build starts from PHP mail as core does.
            $mailer->isMail();
        }

        // Amazon SES delivers to the envelope recipients: To, Cc and Bcc alike, as Mailgun does.
        $destination = [
            'to'  => $this->addresses($mailer->getToAddresses()),
            'cc'  => $this->addresses($mailer->getCcAddresses()),
            'bcc' => $this->addresses($mailer->getBccAddresses()),
        ];

        $configurationSet = (string) $connection->setting('configuration_set', '');

        // "Send bounces to the From address": Amazon SES sends bounce and complaint notifications to the feedback address.
        // The envelope sender is always the From address on SESv2 (AWS, SendEmail), so the setting maps to this field.
        return $this->sender->send(
            (string) $connection->setting('region', SesRegions::DEFAULT),
            $credentials,
            (string) $mailer->From,
            $destination,
            $mime,
            $configurationSet !== '' ? $configurationSet : null,
            feedbackAddress: $connection->return_path ? (string) $mailer->From : null,
        );
    }

    /**
     * Ask Amazon SES how the connection's account is set up. Sends no mail. Used by the connection check.
     *
     * @since 1.4.0
     * @return array{ok: bool, message: string, failure: ?FailureClass}
     */
    public function check(Connection $connection): array
    {
        $credentials = $this->credentials($connection);
        if ($credentials === null) {
            return ['ok' => false, 'message' => (string) $this->problem($connection), 'failure' => FailureClass::Config];
        }

        return $this->sender->probe((string) $connection->setting('region', SesRegions::DEFAULT), $credentials);
    }

    /**
     * The keys in use: the constants when defined, else the stored values. `null` when either is missing.
     *
     * @return array{access_key_id: string, secret_access_key: string}|null
     */
    protected function credentials(Connection $connection): ?array
    {
        $accessKeyId = $this->secrets->constant(self::ACCESS_KEY_CONSTANT)
            ?? $this->secrets->decrypt(is_string($connection->setting('access_key_id')) ? $connection->setting('access_key_id') : null);
        $secretKey = $this->secrets->constant(self::SECRET_KEY_CONSTANT)
            ?? $this->secrets->decrypt(is_string($connection->setting('secret_access_key')) ? $connection->setting('secret_access_key') : null);

        if ($accessKeyId === null || $accessKeyId === '' || $secretKey === null || $secretKey === '') {
            return null;
        }

        return ['access_key_id' => $accessKeyId, 'secret_access_key' => $secretKey];
    }

    /**
     * One secret of the settings. A defined constant wins and nothing typed is stored; an empty field keeps the stored
     * value; a typed value is checked, then encrypted.
     *
     * @param array<string, mixed> $current
     * @param array<string, list<string>> $errors
     */
    protected function secret(
        string $field,
        string $constant,
        string $typed,
        array $current,
        string $pattern,
        string $invalid,
        string $missing,
        array &$errors,
    ): ?string {
        $stored = is_string($current[$field] ?? null) && $current[$field] !== '' ? $current[$field] : null;

        if ($this->secrets->constant($constant) !== null) {
            return $stored;
        }

        if ($typed === '') {
            if ($stored === null) {
                $errors['settings.' . $field][] = $missing;
            }

            return $stored;
        }

        if (!preg_match($pattern, $typed)) {
            $errors['settings.' . $field][] = $invalid;

            return $stored;
        }

        if (!$this->secrets->canEncrypt()) {
            $errors['settings.' . $field][] = __('Set a random MAZE_SMTP_SECRET_KEY (at least 32 characters) or unique WordPress keys and salts in wp-config.php before saving credentials.', 'maze-smtp');

            return $stored;
        }

        return $this->secrets->encrypt($typed);
    }

    /**
     * The address of each recipient pair PHPMailer returns.
     *
     * @param array<int, array{0: string, 1: string}> $pairs
     * @return list<string>
     */
    protected function addresses(array $pairs): array
    {
        return array_values(array_map(static fn (array $pair): string => (string) $pair[0], $pairs));
    }
}
