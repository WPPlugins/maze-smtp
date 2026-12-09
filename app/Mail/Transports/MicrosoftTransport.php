<?php
/**
 * Microsoft 365 transport: the Microsoft Graph API, with the owner's own Entra app.
 *
 * @package MazeSmtp
 * @since   1.3.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Transports;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\Api\GraphMailMessage;
use MazeSmtp\Mail\Api\MicrosoftGraphSender;
use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Mail\TransportResult;
use MazeSmtp\Models\Connection;
use MazeSmtp\OAuth\MicrosoftTenant;
use MazeSmtp\OAuth\OAuthConnectionState;
use MazeSmtp\OAuth\OAuthLifecycle;
use MazeSmtp\OAuth\OAuthRedirectUri;
use MazeSmtp\OAuth\OAuthRefreshJob;
use MazeSmtp\Support\Secrets;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Graph API only (decision 010): there is no SMTP mode for Microsoft 365, because Exchange Online's SMTP AUTH is being
 * turned off for existing tenants at the end of December 2026.
 *
 * Settings: `mode` (always `api`), `client_id`, `client_secret` (encrypted), `tenant_id`, `send_as_shared_mailbox`,
 * plus the sign-in fields kept by {@see OAuthConnectionState}.
 *
 * @since 1.3.0
 */
class MicrosoftTransport implements Transport
{
    public function __construct(
        protected Secrets $secrets,
        protected MicrosoftGraphSender $graph,
        protected OAuthConnectionState $state,
        protected OAuthLifecycle $lifecycle,
        protected OAuthRefreshJob $refresher,
    ) {
    }

    public function mailer(): string
    {
        return 'microsoft';
    }

    public function problem(Connection $connection): ?string
    {
        if ((bool) $connection->setting('paused', false)) {
            /* translators: %s: why the connection is paused. */
            return sprintf(__('Paused: %s Reconnect with Microsoft to resume sending.', 'maze-smtp'), (string) $connection->setting('pause_reason', ''));
        }

        if ((string) $connection->setting('client_id', '') === '') {
            return __('The Microsoft client ID is missing.', 'maze-smtp');
        }

        if ($this->state->clientSecret($connection) === null) {
            return __('The Microsoft client secret is missing or can no longer be read (the site\'s security keys changed). Enter it again.', 'maze-smtp');
        }

        if (!MicrosoftTenant::isValid((string) $connection->setting('tenant_id', MicrosoftTenant::DEFAULT))) {
            return __('The Microsoft tenant is not valid. Enter a tenant ID, a domain, or common, organizations or consumers.', 'maze-smtp');
        }

        if ((bool) $connection->setting('send_as_shared_mailbox', false) && trim($connection->from_email) === '') {
            return __('Enter the shared mailbox address as the From email.', 'maze-smtp');
        }

        if ($this->state->refreshToken($connection) === null) {
            return __('Connect this connection with Microsoft to finish setting it up.', 'maze-smtp');
        }

        return null;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $current
     * @return array{settings: array<string, mixed>, errors: array<string, list<string>>}
     */
    public function normalize(array $input, array $current): array
    {
        $errors = [];

        $clientId = trim(sanitize_text_field((string) ($input['client_id'] ?? '')));
        if ($clientId === '') {
            $errors['settings.client_id'][] = __('Enter the Application (client) ID from your Entra app.', 'maze-smtp');
        }

        $tenant = MicrosoftTenant::normalize(sanitize_text_field((string) ($input['tenant_id'] ?? '')));
        if (!MicrosoftTenant::isValid($tenant)) {
            $errors['settings.tenant_id'][] = __('Enter common, organizations, consumers, a tenant ID or a domain.', 'maze-smtp');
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
            $errors['settings.client_secret'][] = __('Enter the Client secret value from your Entra app.', 'maze-smtp');
        }

        // Tokens belong to the app and the tenant that issued them: a new client ID or tenant starts the sign-in again.
        $sameApp    = ($current['mode'] ?? '') === 'api' && ($current['client_id'] ?? '') === $clientId;
        $sameTenant = ($current['tenant_id'] ?? MicrosoftTenant::DEFAULT) === $tenant;

        $settings = [
            'mode'                   => 'api',
            'client_id'              => $clientId,
            'client_secret'          => $stored,
            'tenant_id'              => $tenant,
            'send_as_shared_mailbox' => filter_var($input['send_as_shared_mailbox'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];

        if ($sameApp && $sameTenant) {
            foreach (OAuthConnectionState::SIGN_IN_KEYS as $key) {
                if (array_key_exists($key, $current)) {
                    $settings[$key] = $current[$key];
                }
            }
        }

        return ['settings' => $settings, 'errors' => $errors];
    }

    /**
     * @return array<string, mixed>
     */
    public function publicSettings(Connection $connection): array
    {
        $lastRefresh = $connection->setting('last_refresh');

        return [
            'mode'                   => 'api',
            'client_id'              => (string) $connection->setting('client_id', ''),
            'has_client_secret'      => $this->state->clientSecret($connection) !== null,
            'tenant_id'              => (string) $connection->setting('tenant_id', MicrosoftTenant::DEFAULT),
            'send_as_shared_mailbox' => (bool) $connection->setting('send_as_shared_mailbox', false),
            'authorized'             => $this->state->refreshToken($connection) !== null,
            'oauth_account_email'    => (string) $connection->setting('oauth_account_email', ''),
            'redirect_uri'           => OAuthRedirectUri::microsoft(),
            'paused'                 => (bool) $connection->setting('paused', false),
            'pause_reason'           => (string) $connection->setting('pause_reason', ''),
            'last_refresh'           => is_array($lastRefresh) ? [
                'at'      => (string) ($lastRefresh['at'] ?? ''),
                'ok'      => (bool) ($lastRefresh['ok'] ?? false),
                'message' => (string) ($lastRefresh['message'] ?? ''),
            ] : null,
        ];
    }

    /**
     * Graph sends the message; PHPMailer only builds it.
     */
    public function configure(PHPMailer $mailer, Connection $connection): void
    {
    }

    /**
     * Build the message with PHPMailer, then send it through Graph. A token that is due is refreshed first, once under
     * the connection's lock (see OAuthRefreshJob::ensureFresh). A sign-in that Microsoft refuses pauses the connection
     * through the lifecycle.
     */
    public function send(PHPMailer $mailer, Connection $connection): TransportResult
    {
        $connection = $this->refresher->ensureFresh($connection);

        try {
            PreSend::run($mailer);
            $message = GraphMailMessage::fromPhpMailer($mailer);
        } catch (PHPMailerException $e) {
            return TransportResult::failed(FailureClass::ContentRejected, trim($e->getMessage()), '', 'Microsoft Graph');
        } finally {
            $mailer->isMail();
        }

        $recipients  = count($mailer->getAllRecipientAddresses());
        $credentials = array_merge($this->state->credentials($connection), [
            'tenant'         => (string) $connection->setting('tenant_id', MicrosoftTenant::DEFAULT),
            'from_email'     => $connection->from_email,
            'shared_mailbox' => (bool) $connection->setting('send_as_shared_mailbox', false),
        ]);

        // The Graph sender refreshes a due token itself, outside the refresh lock. A token still due after the wait means
        // nothing was sent, so the attempt is a temporary failure instead.
        if (OAuthConnectionState::accessTokenDue((string) $credentials['access_token'], (int) $credentials['token_expires_at'], time())) {
            return TransportResult::failed(FailureClass::Connection, __('The Microsoft sign-in is being refreshed by another request, so nothing was sent. MazeSMTP will try again.', 'maze-smtp'), '', 'Microsoft Graph');
        }

        $outcome = $this->graph->send($credentials, $message);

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
