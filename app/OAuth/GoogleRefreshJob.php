<?php
/**
 * Refreshes Google access tokens before they expire, on WP-Cron.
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
 * Runs every minute (see {@see \MazeSmtp\Providers\OAuthServiceProvider}). It refreshes only the Google API
 * connections that are enabled, not paused, signed in, and due within five minutes. A paused connection is skipped, so
 * a sign-in that Google refused produces one pause and one alert.
 *
 * @since 1.2.0
 */
final class GoogleRefreshJob
{
    public function __construct(
        protected ConnectionRepository $connections,
        protected GoogleOAuth $oauth,
        protected GoogleConnectionState $state,
        protected GoogleLifecycle $lifecycle,
        protected RefreshRetry $retry,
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
                $this->refresh($connection);
            } catch (\Throwable) {
                // One connection that cannot be read or saved must not stop the others from refreshing, and the screen
                // must still show why it has not refreshed.
                $this->noteFailure($connection);
            }
        }

        return $due;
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
     * Whether the connection is a Google API connection that needs a new access token now.
     */
    public function isDue(Connection $connection): bool
    {
        if ($connection->mailer !== 'google' || !$connection->enabled) {
            return false;
        }

        if ((string) $connection->setting('mode', 'smtp') !== 'api' || (bool) $connection->setting('paused', false)) {
            return false;
        }

        if ($this->state->refreshToken($connection) === null) {
            return false;
        }

        $expiresAt = (int) $connection->setting('token_expires_at', 0);

        return $expiresAt <= 0 || $expiresAt - GoogleConnectionState::REFRESH_LEEWAY <= time();
    }

    private function refresh(Connection $connection): void
    {
        $credentials = $this->state->credentials($connection);
        $refreshed   = $this->retry->run(fn (): array => $this->oauth->refresh(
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
