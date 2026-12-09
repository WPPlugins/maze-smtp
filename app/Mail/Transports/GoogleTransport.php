<?php
/**
 * Google Workspace transport: SMTP with an app password, or the Gmail API with the owner's own Google Cloud client.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Transports;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\Api\GmailApiSender;
use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Mail\TransportResult;
use MazeSmtp\Models\Connection;
use MazeSmtp\OAuth\OAuthConnectionState;
use MazeSmtp\OAuth\OAuthLifecycle;
use MazeSmtp\OAuth\OAuthRefreshJob;
use MazeSmtp\OAuth\OAuthRedirectUri;
use MazeSmtp\Support\Secrets;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Two modes, one mailer. `smtp` is the SMTP transport with Gmail's host and port; the stored settings are the ones
 * {@see SmtpTransport} reads, so that transport does the sending. `api` builds the message with PHPMailer and posts
 * it to the Gmail API.
 *
 * Settings, `smtp` mode: `mode`, `preset`, `username` (the full Google address) and `password` (an app password,
 * encrypted), plus the `host`, `port`, `encryption` and `auth` values the preset sets.
 * Settings, `api` mode: `mode`, `client_id`, `client_secret` (encrypted) and the sign-in fields kept by
 * {@see OAuthConnectionState}.
 *
 * @since 1.2.0
 */
class GoogleTransport implements Transport
{
    /**
     * The SMTP endpoints the owner can choose. Gmail's own host, on the two ports Google documents.
     *
     * @var array<string, array{host: string, port: int, encryption: string, label: string}>
     */
    public const PRESETS = [
        'gmail_tls_587' => ['host' => 'smtp.gmail.com', 'port' => 587, 'encryption' => 'tls', 'label' => 'smtp.gmail.com:587 (STARTTLS)'],
        'gmail_ssl_465' => ['host' => 'smtp.gmail.com', 'port' => 465, 'encryption' => 'ssl', 'label' => 'smtp.gmail.com:465 (SSL/TLS)'],
    ];

    public const MODES = ['smtp', 'api'];

    /** Settings a new API connection starts without; an edit that keeps the same client keeps them. */
    private const SIGN_IN_KEYS = OAuthConnectionState::SIGN_IN_KEYS;

    public function __construct(
        protected Secrets $secrets,
        protected SmtpTransport $smtp,
        protected GmailApiSender $api,
        protected OAuthConnectionState $state,
        protected OAuthLifecycle $lifecycle,
        protected OAuthRefreshJob $refresher,
    ) {
    }

    public function mailer(): string
    {
        return 'google';
    }

    public function problem(Connection $connection): ?string
    {
        $mode = (string) $connection->setting('mode', 'smtp');

        if ($mode === 'smtp') {
            return $this->smtp->problem($connection);
        }

        if ($mode !== 'api') {
            return __('Choose SMTP with an app password, or the Gmail API, for this connection.', 'maze-smtp');
        }

        if ((bool) $connection->setting('paused', false)) {
            /* translators: %s: why the connection is paused. */
            return sprintf(__('Paused: %s Reconnect with Google to resume sending.', 'maze-smtp'), (string) $connection->setting('pause_reason', ''));
        }

        if ((string) $connection->setting('client_id', '') === '') {
            return __('The Google client ID is missing.', 'maze-smtp');
        }

        if ($this->state->clientSecret($connection) === null) {
            return __('The Google client secret is missing or can no longer be read (the site\'s security keys changed). Enter it again.', 'maze-smtp');
        }

        if ($this->state->refreshToken($connection) === null) {
            return __('Connect this connection with Google to finish setting it up.', 'maze-smtp');
        }

        return null;
    }

    public function normalize(array $input, array $current): array
    {
        $errors = [];
        $mode   = (string) ($input['mode'] ?? 'smtp');

        if (!in_array($mode, self::MODES, true)) {
            $errors['settings.mode'][] = __('Choose SMTP with an app password, or the Gmail API.', 'maze-smtp');
        }

        if ($mode === 'api') {
            return $this->normalizeApi($input, $current, $errors);
        }

        return $this->normalizeSmtp($input, $current, $errors);
    }

    public function publicSettings(Connection $connection): array
    {
        $lastRefresh = $connection->setting('last_refresh');

        return [
            'mode'                => (string) $connection->setting('mode', 'smtp'),
            'preset'              => (string) $connection->setting('preset', 'gmail_tls_587'),
            'presets'             => array_map(static fn (array $preset): string => $preset['label'], self::PRESETS),
            'username'            => (string) $connection->setting('username', ''),
            'has_password'        => is_string($connection->setting('password')) && $connection->setting('password') !== '',
            'password_constant'   => $this->secrets->constant('SMTP_PASSWORD') !== null,
            'client_id'           => (string) $connection->setting('client_id', ''),
            'has_client_secret'   => $this->state->clientSecret($connection) !== null,
            'authorized'          => $this->state->refreshToken($connection) !== null,
            'oauth_account_email' => (string) $connection->setting('oauth_account_email', ''),
            'redirect_uri'        => OAuthRedirectUri::google(),
            'paused'              => (bool) $connection->setting('paused', false),
            'pause_reason'        => (string) $connection->setting('pause_reason', ''),
            'last_refresh'        => is_array($lastRefresh) ? [
                'at'      => (string) ($lastRefresh['at'] ?? ''),
                'ok'      => (bool) ($lastRefresh['ok'] ?? false),
                'message' => (string) ($lastRefresh['message'] ?? ''),
            ] : null,
        ];
    }

    public function configure(PHPMailer $mailer, Connection $connection): void
    {
        if ((string) $connection->setting('mode', 'smtp') === 'smtp') {
            $this->smtp->configure($mailer, $connection);
        }
    }

    public function send(PHPMailer $mailer, Connection $connection): TransportResult
    {
        if ((string) $connection->setting('mode', 'smtp') === 'smtp') {
            return $this->smtp->send($mailer, $connection);
        }

        return $this->sendThroughGmail($mailer, $connection);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $current
     * @param array<string, list<string>> $errors
     * @return array{settings: array<string, mixed>, errors: array<string, list<string>>}
     */
    private function normalizeSmtp(array $input, array $current, array $errors): array
    {
        $preset   = (string) ($input['preset'] ?? 'gmail_tls_587');
        if (!isset(self::PRESETS[$preset])) {
            $errors['settings.preset'][] = __('Choose the port: 587 with STARTTLS, or 465 with SSL/TLS.', 'maze-smtp');
            $preset = 'gmail_tls_587';
        }
        $endpoint = self::PRESETS[$preset];

        $username = trim(sanitize_text_field((string) ($input['username'] ?? '')));
        if (!is_email($username)) {
            $errors['settings.username'][] = __('Enter the full Google address, for example you@yourdomain.com.', 'maze-smtp');
        }

        // Google shows an app password in four groups with spaces; the spaces are not part of it.
        $password = (string) preg_replace('/\s+/', '', (string) ($input['password'] ?? ''));
        $stored   = null;
        if ($this->secrets->constant('SMTP_PASSWORD') === null) {
            if ($password !== '') {
                if ($this->secrets->canEncrypt()) {
                    $stored = $this->secrets->encrypt($password);
                } else {
                    $errors['settings.password'][] = __('Set a random MAZE_SMTP_SECRET_KEY (at least 32 characters) or unique WordPress keys and salts in wp-config.php before saving credentials.', 'maze-smtp');
                }
            } elseif (is_string($current['password'] ?? null) && $current['password'] !== '' && ($current['mode'] ?? '') === 'smtp') {
                $stored = $current['password'];
            } else {
                $errors['settings.password'][] = __('Enter the 16-character app password from Google.', 'maze-smtp');
            }
        }

        return [
            'settings' => [
                'mode'       => 'smtp',
                'preset'     => $preset,
                'host'       => $endpoint['host'],
                'port'       => $endpoint['port'],
                'encryption' => $endpoint['encryption'],
                'auth'       => true,
                'username'   => $username,
                'password'   => $stored,
            ],
            'errors'   => $errors,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $current
     * @param array<string, list<string>> $errors
     * @return array{settings: array<string, mixed>, errors: array<string, list<string>>}
     */
    private function normalizeApi(array $input, array $current, array $errors): array
    {
        $clientId = trim(sanitize_text_field((string) ($input['client_id'] ?? '')));
        if ($clientId === '') {
            $errors['settings.client_id'][] = __('Enter the Client ID from your Google Cloud OAuth client.', 'maze-smtp');
        }

        $secret = trim((string) ($input['client_secret'] ?? ''));
        $stored = null;
        if ($secret !== '') {
            if ($this->secrets->canEncrypt()) {
                $stored = $this->secrets->encrypt($secret);
            } else {
                $errors['settings.client_secret'][] = __('Set a random MAZE_SMTP_SECRET_KEY (at least 32 characters) or unique WordPress keys and salts in wp-config.php before saving credentials.', 'maze-smtp');
            }
        } elseif (is_string($current['client_secret'] ?? null) && $current['client_secret'] !== '') {
            $stored = $current['client_secret'];
        } else {
            $errors['settings.client_secret'][] = __('Enter the Client Secret from your Google Cloud OAuth client.', 'maze-smtp');
        }

        // Tokens belong to the client that issued them: a new client ID starts the sign-in again.
        $sameClient = ($current['mode'] ?? '') === 'api' && ($current['client_id'] ?? '') === $clientId;
        $settings   = [
            'mode'          => 'api',
            'client_id'     => $clientId,
            'client_secret' => $stored,
        ];
        if ($sameClient) {
            foreach (self::SIGN_IN_KEYS as $key) {
                if (array_key_exists($key, $current)) {
                    $settings[$key] = $current[$key];
                }
            }
        }

        return ['settings' => $settings, 'errors' => $errors];
    }

    /**
     * Build the message with PHPMailer, then post the raw MIME to Gmail. Tokens refreshed on the way are stored, and a
     * sign-in that Google refuses pauses the connection through the lifecycle.
     */
    private function sendThroughGmail(PHPMailer $mailer, Connection $connection): TransportResult
    {
        try {
            PreSend::run($mailer);
            $mime = (string) $mailer->getSentMIMEMessage();
        } catch (PHPMailerException $e) {
            return TransportResult::failed(FailureClass::ContentRejected, trim($e->getMessage()), '', 'Gmail API');
        } finally {
            $mailer->isMail();
        }

        // Only the refresh lock holder may refresh the token: the sender would refresh it outside the lock. A token still
        // due after the wait means nothing was sent, so the attempt is a temporary failure.
        $connection  = $this->refresher->ensureFresh($connection);
        $credentials = $this->state->credentials($connection);
        if (OAuthConnectionState::accessTokenDue((string) $credentials['access_token'], (int) $credentials['token_expires_at'], time())) {
            return TransportResult::failed(FailureClass::Connection, __('The Google sign-in is being refreshed by another request, so nothing was sent. MazeSMTP will try again.', 'maze-smtp'), '', 'Gmail API');
        }

        $recipients = count($mailer->getAllRecipientAddresses());
        $outcome    = $this->api->send($credentials, $mime);

        if ($outcome['tokens'] !== null) {
            $connection = $this->lifecycle->refreshed($connection, $outcome['tokens']);
        }
        if ($outcome['refresh_error'] !== null) {
            $this->lifecycle->refreshFailed($connection, $outcome['refresh_error']['code'], $outcome['refresh_error']['message']);
        }

        $details = $outcome['details'] . "\nRecipients: " . $recipients;

        if ($outcome['ok']) {
            return TransportResult::delivered($details, $outcome['id']);
        }

        return TransportResult::failed($outcome['failure'] ?? FailureClass::Unknown, $outcome['message'], '', $details);
    }
}
