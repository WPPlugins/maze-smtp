<?php
/**
 * What happens to a Google connection when its sign-in is refreshed, lost or granted again.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\OAuth;

defined('ABSPATH') || exit;

use MazeSmtp\Alerts\SignInAlert;
use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Models\Connection;

/**
 * The lifecycle: a refresh that fails for good (Authentication) pauses the
 * connection and sends one alert. The pause holds until the owner signs in again, and that sign-in clears it. A
 * temporary failure is retried and keeps the connection sending.
 *
 * Both the refresh job and the send path use this class, so a connection is paused and alerted once however it fails.
 *
 * @since 1.2.0
 */
final class GoogleLifecycle
{
    public function __construct(
        protected GoogleConnectionState $state,
        protected SignInAlert $alert,
    ) {
    }

    /**
     * A refresh worked: keep the new tokens and the result.
     *
     * @since 1.2.0
     * @param array<string, mixed> $tokens
     */
    public function refreshed(Connection $connection, array $tokens): Connection
    {
        $connection = $this->state->storeTokens($connection, $tokens);

        return $this->state->recordRefresh($connection, true);
    }

    /**
     * A refresh failed. A temporary failure is only recorded. A failure that means the sign-in is gone pauses the
     * connection, and the alert goes out only when this call is the one that paused it.
     *
     * @since 1.2.0
     */
    public function refreshFailed(Connection $connection, string $code, string $message): Connection
    {
        $classified = OAuthErrorClassifier::classify($code, $message);
        $connection = $this->state->recordRefresh($connection, false, $classified['code'], $this->safe($message));

        if ($classified['failure'] !== FailureClass::Auth) {
            return $connection;
        }

        $reason = self::reasonFor($classified['code']);
        if ($this->state->pause($connection, $reason)) {
            $this->alert->signInLost($connection, $reason);
        }

        return $connection;
    }

    /**
     * The owner signed in again: keep the new tokens, record the result and clear the pause.
     *
     * @since 1.2.0
     * @param array<string, mixed> $tokens
     */
    public function reconnected(Connection $connection, array $tokens): Connection
    {
        $connection = $this->state->storeTokens($connection, $tokens);
        $connection = $this->state->recordRefresh($connection, true);

        return $this->state->resume($connection);
    }

    /**
     * The sentence shown in the connection screen and in the alert.
     *
     * @since 1.2.0
     */
    public static function reasonFor(string $code): string
    {
        return $code === OAuthErrorClassifier::EXPIRED
            ? __('The Google sign-in expired or was revoked.', 'maze-smtp')
            : __('Google refused the saved sign-in.', 'maze-smtp');
    }

    /**
     * Keeps the stored message short and single-line.
     */
    private function safe(string $message): string
    {
        return mb_substr((string) preg_replace('/\s+/', ' ', trim($message)), 0, 300);
    }
}
