<?php
/**
 * Reads and writes the Google sign-in stored on a connection.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\OAuth;

defined('ABSPATH') || exit;

use MazeSmtp\Models\Connection;
use MazeSmtp\Repositories\ConnectionRepository;
use MazeSmtp\Support\Secrets;

/**
 * Everything Google-specific lives in the connection's own settings (no new table): the client secret, the tokens
 * (encrypted with {@see Secrets}), when the access token expires, which account signed in, the last refresh result,
 * and whether the connection is paused.
 *
 * @since 1.2.0
 */
final class OAuthConnectionState
{
    /** Refresh when the access token has less than this many seconds left. */
    public const REFRESH_LEEWAY = 300;

    /** Settings the Gmail API connection carries across an edit that keeps the same client. */
    public const SIGN_IN_KEYS = [
        'access_token', 'refresh_token', 'token_expires_at', 'oauth_account_email',
        'last_refresh', 'paused', 'pause_reason', 'paused_at',
    ];

    public function __construct(
        protected ConnectionRepository $connections,
        protected Secrets $secrets,
    ) {
    }

    /**
     * Whether an access token must be refreshed before a request uses it, with the same rule the API senders apply.
     *
     * @since 1.5.0
     */
    public static function accessTokenDue(string $accessToken, int $expiresAt, int $now): bool
    {
        return $accessToken === '' || $expiresAt <= 0 || $expiresAt - self::REFRESH_LEEWAY <= $now;
    }

    /**
     * The decrypted credentials the sender needs. Missing values come back as empty strings.
     *
     * @since 1.2.0
     * @return array{client_id: string, client_secret: string, access_token: string, refresh_token: string, token_expires_at: int}
     */
    public function credentials(Connection $connection): array
    {
        return [
            'client_id'        => (string) $connection->setting('client_id', ''),
            'client_secret'    => (string) $this->secrets->decrypt($this->stored($connection, 'client_secret')),
            'access_token'     => (string) $this->secrets->decrypt($this->stored($connection, 'access_token')),
            'refresh_token'    => (string) $this->secrets->decrypt($this->stored($connection, 'refresh_token')),
            'token_expires_at' => (int) $connection->setting('token_expires_at', 0),
        ];
    }

    /**
     * The refresh token in plain text, or `null` when the connection has none or it can no longer be read.
     *
     * @since 1.2.0
     */
    public function refreshToken(Connection $connection): ?string
    {
        $token = $this->secrets->decrypt($this->stored($connection, 'refresh_token'));

        return $token === null || $token === '' ? null : $token;
    }

    /**
     * The client secret in plain text, or `null` when it is missing or unreadable.
     *
     * @since 1.2.0
     */
    public function clientSecret(Connection $connection): ?string
    {
        $secret = $this->secrets->decrypt($this->stored($connection, 'client_secret'));

        return $secret === null || $secret === '' ? null : $secret;
    }

    /**
     * Store tokens from a code exchange or a refresh. An empty refresh token keeps the stored one, except on a new sign-in
     * (`$newSignIn`), where the stored token and account belonged to the previous grant and are cleared.
     *
     * @since 1.2.0
     * @param array<string, mixed> $tokens
     */
    public function storeTokens(Connection $connection, array $tokens, bool $newSignIn = false): Connection
    {
        $access  = (string) ($tokens['access_token'] ?? '');
        $changes = [
            'access_token'     => $access === '' ? '' : $this->secrets->encrypt($access),
            'token_expires_at' => (int) ($tokens['token_expires_at'] ?? 0),
        ];

        $refresh = (string) ($tokens['refresh_token'] ?? '');
        if ($refresh !== '') {
            $changes['refresh_token'] = $this->secrets->encrypt($refresh);
        } elseif ($newSignIn) {
            // A new sign-in is another grant: the refresh token the connection held belonged to the previous one.
            $changes['refresh_token'] = '';
        }

        if (is_string($tokens['oauth_account_email'] ?? null) && $tokens['oauth_account_email'] !== '') {
            $changes['oauth_account_email'] = $tokens['oauth_account_email'];
        } elseif ($newSignIn) {
            $changes['oauth_account_email'] = '';
        }

        return $this->merge($connection, $changes);
    }

    /**
     * Keep the last refresh result for the connection screen: when it ran, whether it worked, and why not.
     *
     * @since 1.2.0
     */
    public function recordRefresh(Connection $connection, bool $ok, string $code = '', string $message = ''): Connection
    {
        return $this->merge($connection, [
            'last_refresh' => [
                'at'      => gmdate('Y-m-d H:i:s'),
                'ok'      => $ok,
                'code'    => $code,
                'message' => $message,
            ],
        ]);
    }

    /**
     * Pause the connection: it is skipped for sending until the owner reconnects.
     *
     * @since 1.2.0
     * @return bool `true` when this call paused it; `false` when it was already paused (no second pause is recorded).
     */
    public function pause(Connection $connection, string $reason): bool
    {
        // The check and the write happen under the repository's lock, so two requests cannot both pause it.
        $paused = false;
        $this->connections->patchSettings($connection->id, static function (array $settings) use ($reason, &$paused): array {
            if ((bool) ($settings['paused'] ?? false)) {
                return $settings;
            }

            $paused = true;
            $settings['paused']       = true;
            $settings['pause_reason'] = $reason;
            $settings['paused_at']    = gmdate('Y-m-d H:i:s');

            return $settings;
        });

        return $paused;
    }

    /**
     * Clear the pause after a fresh sign-in.
     *
     * @since 1.2.0
     */
    public function resume(Connection $connection): Connection
    {
        return $this->merge($connection, ['paused' => false, 'pause_reason' => '', 'paused_at' => null]);
    }

    /**
     * The value of a setting as stored (still encrypted).
     */
    private function stored(Connection $connection, string $key): ?string
    {
        $value = $connection->setting($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Write settings and return the saved connection. The change is applied to the settings as they are stored at
     * that moment, not to the copy this request read earlier.
     *
     * @param array<string, mixed> $changes
     */
    private function merge(Connection $connection, array $changes): Connection
    {
        $updated = $this->connections->patchSettings($connection->id, static function (array $settings) use ($changes): array {
            foreach ($changes as $key => $value) {
                $settings[$key] = $value;
            }

            return $settings;
        });

        return $updated ?? $connection;
    }
}
