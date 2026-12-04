<?php
/**
 * Refreshes OAuth access tokens (Google and Microsoft 365) before they expire, on WP-Cron.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\OAuth;

defined('ABSPATH') || exit;

use MazeSmtp\Models\Connection;
use MazeSmtp\Repositories\ConnectionRepository;

/**
 * Runs every minute (see {@see \MazeSmtp\Providers\OAuthServiceProvider}). It refreshes only the Google and Microsoft API
 * connections that are enabled, not paused, signed in, and due within five minutes. A paused connection is skipped, so
 * a sign-in that the provider refused is paused once and then left alone until the owner signs in again.
 *
 * @since 1.2.0
 */
final class OAuthRefreshJob
{
    /** The mailers whose sign-in this job refreshes. */
    private const MAILERS = ['google', 'microsoft'];

    /** How many times a caller waits for a refresh that another request holds, and how long each wait lasts. */
    private const LOCK_ATTEMPTS = 5;

    private const LOCK_WAIT_MS = 200;

    public function __construct(
        protected ConnectionRepository $connections,
        protected GoogleOAuth $oauth,
        protected OAuthConnectionState $state,
        protected OAuthLifecycle $lifecycle,
        protected RefreshRetry $retry,
        protected MicrosoftOAuth $microsoft,
    ) {
    }

    /**
     * @since 1.2.0
     * @return int The number of connections that were due.
     */
    public function run(): int
    {
        $due = 0;

        foreach ($this->connections->all() as $connection) {
            if (!$this->isDue($connection)) {
                continue;
            }

            $due++;

            try {
                $this->ensureFresh($connection);
            } catch (\Throwable) {
                // One connection that cannot be read or saved must not stop the others from refreshing, and the screen
                // must still show why it has not refreshed.
                $this->noteFailure($connection);
            }
        }

        return $due;
    }

    /**
     * Make sure the connection's access token is fresh before a send or a background run uses it. Only one request
     * refreshes a connection at a time: the refresh runs under the connection's lock, and it reads the stored tokens
     * again first. A caller that waited for another refresh finds the new token and makes no request, so a refresh token
     * that the provider may have rotated is never sent a second time. When the lock stays busy, the stored connection is
     * returned as it is.
     *
     * @since 1.3.0
     */
    public function ensureFresh(Connection $connection): Connection
    {
        for ($attempt = 1; $attempt <= self::LOCK_ATTEMPTS; $attempt++) {
            [$locked, $current] = $this->connections->attemptRefresh(
                $connection->id,
                fn (): Connection => $this->refreshIfStillDue($connection),
            );

            if ($locked && $current instanceof Connection) {
                return $current;
            }

            usleep(self::LOCK_WAIT_MS * 1000);
        }

        return $this->connections->find($connection->id) ?? $connection;
    }

    /**
     * The work under the lock: the stored connection is read again, and refreshed only when it is still due.
     */
    private function refreshIfStillDue(Connection $connection): Connection
    {
        $current = $this->connections->find($connection->id) ?? $connection;
        if (!$this->isDue($current)) {
            return $current;
        }

        try {
            $this->refresh($current);
        } catch (\Throwable) {
            $this->noteFailure($current);
        }

        return $this->connections->find($connection->id) ?? $current;
    }

    /**
     * Keep the failure in the connection's last-refresh record. A failure to write that record is left for the next run.
     */
    private function noteFailure(Connection $connection): void
    {
        try {
            $this->state->recordRefresh($connection, false, OAuthErrorClassifier::UNKNOWN, 'The refresh could not be completed. MazeSMTP tries again on the next check.');
        } catch (\Throwable) {
            return;
        }
    }

    /**
     * Whether the connection is an OAuth API connection that needs a new access token now.
     *
     * @since 1.2.0
     */
    public function isDue(Connection $connection): bool
    {
        if (!in_array($connection->mailer, self::MAILERS, true) || !$connection->enabled) {
            return false;
        }

        if ((string) $connection->setting('mode', 'smtp') !== 'api' || (bool) $connection->setting('paused', false)) {
            return false;
        }

        if ($this->state->refreshToken($connection) === null) {
            return false;
        }

        $expiresAt = (int) $connection->setting('token_expires_at', 0);

        return $expiresAt <= 0 || $expiresAt - OAuthConnectionState::REFRESH_LEEWAY <= time();
    }

    private function refresh(Connection $connection): void
    {
        $credentials = $this->state->credentials($connection);
        $refreshed   = $this->retry->run(fn (): array => $connection->mailer === 'microsoft'
            ? $this->microsoft->refresh(
                (string) $connection->setting('tenant_id', MicrosoftTenant::DEFAULT),
                $credentials['client_id'],
                $credentials['client_secret'],
                $credentials['refresh_token'],
            )
            : $this->oauth->refresh(
                $credentials['client_id'],
                $credentials['client_secret'],
                $credentials['refresh_token'],
            ));

        if ($refreshed['ok'] === true) {
            $this->lifecycle->refreshed($connection, $refreshed['result']['tokens']);

            return;
        }

        $this->lifecycle->refreshFailed(
            $connection,
            (string) ($refreshed['result']['code'] ?? OAuthErrorClassifier::UNKNOWN),
            (string) ($refreshed['result']['message'] ?? ''),
        );
    }
}
