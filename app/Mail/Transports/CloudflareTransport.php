<?php
/**
 * Cloudflare Email Sending API transport.
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Transports;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\Api\CloudflareSender;
use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Mail\TransportResult;
use MazeSmtp\Models\Connection;
use MazeSmtp\Support\Secrets;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Sends through Cloudflare Email Sending with an API token. PHPMailer builds the message exactly as for SMTP and the raw
 * MIME is sent to `send_raw`, so the logged headers are the bytes Cloudflare received.
 *
 * Settings: `account_id` (the account's 32-character ID, plain: it is not a secret) and `api_token` (encrypted with
 * {@see Secrets}). `MAZE_SMTP_CLOUDFLARE_API_TOKEN` and `MAZE_SMTP_CLOUDFLARE_ACCOUNT_ID`, when `wp-config.php` defines
 * them, are the values of every Cloudflare connection: a defined constant wins, and a stored token is kept, so removing
 * the constant restores it.
 *
 * @since 1.5.0
 */
class CloudflareTransport implements Transport, ConnectionCheck
{
    /** The `wp-config.php` constant names, without the `MAZE_SMTP_` prefix that {@see Secrets::constant()} adds. */
    public const TOKEN_CONSTANT = 'CLOUDFLARE_API_TOKEN';

    public const ACCOUNT_CONSTANT = 'CLOUDFLARE_ACCOUNT_ID';

    /** A Cloudflare account ID: 32 hexadecimal characters, as the dashboard shows it. */
    public const ACCOUNT_ID_PATTERN = '/^[0-9a-f]{32}$/i';

    public function __construct(
        protected Secrets $secrets,
        protected CloudflareSender $sender,
    ) {
    }

    public function mailer(): string
    {
        return 'cloudflare';
    }

    public function problem(Connection $connection): ?string
    {
        if ($this->accountId($connection) === null) {
            return __('The Cloudflare account ID is missing. Copy it from the Cloudflare dashboard.', 'maze-smtp');
        }

        if ($this->token($connection) === null) {
            return __('The Cloudflare API token is missing or can no longer be read (the site\'s security keys changed). Enter it again.', 'maze-smtp');
        }

        return null;
    }

    public function normalize(array $input, array $current): array
    {
        $errors = [];

        // The account ID is plain; an empty field keeps the stored one. While the account constant is defined it is the account
        // in use, and the field is hidden: what the form posts is then not stored, or it would overwrite the saved ID.
        $typed         = strtolower(trim((string) ($input['account_id'] ?? '')));
        $storedAccount = is_string($current['account_id'] ?? null) ? $current['account_id'] : '';
        $accountId     = $storedAccount;

        if ($this->secrets->constant(self::ACCOUNT_CONSTANT) === null) {
            if ($typed !== '' && preg_match(self::ACCOUNT_ID_PATTERN, $typed) !== 1) {
                $errors['settings.account_id'][] = __('That does not look like a Cloudflare account ID. Copy the 32 letters and digits from the Cloudflare dashboard.', 'maze-smtp');
            } elseif ($typed !== '') {
                $accountId = $typed;
            } elseif ($storedAccount === '') {
                $errors['settings.account_id'][] = __('Enter the account ID.', 'maze-smtp');
            }
        }

        // The token is secret. A defined constant is the token in use, so nothing typed is stored; an empty field keeps the
        // stored token, so the form never needs to show it.
        $currentToken = is_string($current['api_token'] ?? null) && $current['api_token'] !== '' ? $current['api_token'] : null;
        $typedToken   = trim((string) ($input['api_token'] ?? ''));
        $stored       = $currentToken;

        if ($this->secrets->constant(self::TOKEN_CONSTANT) !== null) {
            $stored = $currentToken;
        } elseif ($typedToken !== '') {
            if (preg_match('/\s/', $typedToken) === 1 || strlen($typedToken) < 16) {
                $errors['settings.api_token'][] = __('That does not look like a Cloudflare API token. Copy it again from the Cloudflare dashboard.', 'maze-smtp');
            } elseif (!$this->secrets->canEncrypt()) {
                $errors['settings.api_token'][] = __('Set a random MAZE_SMTP_SECRET_KEY (at least 32 characters) or unique WordPress keys and salts in wp-config.php before saving credentials.', 'maze-smtp');
            } else {
                $stored = $this->secrets->encrypt($typedToken);
            }
        } elseif ($currentToken === null) {
            $errors['settings.api_token'][] = __('Enter the API token.', 'maze-smtp');
        }

        return [
            'settings' => [
                'account_id' => $accountId,
                'api_token'  => $stored,
            ],
            'errors'   => $errors,
        ];
    }

    public function publicSettings(Connection $connection): array
    {
        return [
            'account_id'          => $this->accountId($connection) ?? '',
            'has_api_token'       => is_string($connection->setting('api_token')) && $connection->setting('api_token') !== '',
            'api_token_constant'  => $this->secrets->constant(self::TOKEN_CONSTANT) !== null,
            'account_id_constant' => $this->secrets->constant(self::ACCOUNT_CONSTANT) !== null,
        ];
    }

    public function configure(PHPMailer $mailer, Connection $connection): void
    {
        // Build the message as for SMTP: CRLF line endings, To and Subject in the header block, no Bcc header.
        // PHPMailer never sends it; this transport posts the result.
        $mailer->isSMTP();
    }

    public function send(PHPMailer $mailer, Connection $connection): TransportResult
    {
        $accountId = $this->accountId($connection);
        $token     = $this->token($connection);
        if ($accountId === null || $token === null) {
            // Checked before configure(). Nothing was configured here, but the shared mailer still ends in PHP mail mode, as on
            // every other path.
            $mailer->isMail();

            return TransportResult::failed(FailureClass::Config, (string) $this->problem($connection));
        }

        $this->configure($mailer, $connection);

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

        // Cloudflare delivers to the envelope recipients given here: To, Cc and Bcc alike, as Mailgun and Amazon SES do.
        $recipients = $this->envelopeRecipients($mailer);

        return $this->sender->send($accountId, $token, (string) $mailer->From, $recipients, $mime);
    }

    /**
     * Ask Cloudflare whether the connection's token is valid for its account. Sends no mail. Used by the connection check.
     *
     * @since 1.5.0
     * @return array{ok: bool, message: string, failure: ?FailureClass}
     */
    public function check(Connection $connection): array
    {
        $accountId = $this->accountId($connection);
        $token     = $this->token($connection);
        if ($accountId === null || $token === null) {
            return ['ok' => false, 'message' => (string) $this->problem($connection), 'failure' => FailureClass::Config];
        }

        return $this->sender->check($accountId, $token);
    }

    /**
     * The envelope recipients in the letter case they were given, each once. PHPMailer keys its recipient map by the
     * lower-cased address, but the local part of an address is case-sensitive (RFC 5321, section 2.4), so the addresses come
     * from the To, Cc and Bcc lists instead.
     *
     * @return list<string>
     */
    protected function envelopeRecipients(PHPMailer $mailer): array
    {
        $seen      = [];
        $addresses = [];

        foreach ([$mailer->getToAddresses(), $mailer->getCcAddresses(), $mailer->getBccAddresses()] as $pairs) {
            foreach ($pairs as $pair) {
                $address = (string) $pair[0];
                $key     = strtolower($address);

                if ($address === '' || isset($seen[$key])) {
                    continue;
                }

                $seen[$key]  = true;
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    /**
     * The account ID in use: the constant when defined, else the stored value. `null` when there is none.
     */
    protected function accountId(Connection $connection): ?string
    {
        $constant = $this->secrets->constant(self::ACCOUNT_CONSTANT);
        if ($constant !== null) {
            return $constant;
        }

        $stored = $connection->setting('account_id');

        return is_string($stored) && $stored !== '' ? $stored : null;
    }

    /**
     * The API token in use: the constant when defined, else the stored token. `null` when it is missing or unreadable.
     */
    protected function token(Connection $connection): ?string
    {
        $constant = $this->secrets->constant(self::TOKEN_CONSTANT);
        if ($constant !== null) {
            return $constant;
        }

        $plain = $this->secrets->decrypt(is_string($connection->setting('api_token')) ? $connection->setting('api_token') : null);

        return $plain === null || $plain === '' ? null : $plain;
    }
}
