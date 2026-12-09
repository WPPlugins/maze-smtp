<?php
/**
 * What happens to an OAuth connection (Google or Microsoft) when its sign-in is refreshed, lost or granted again.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\OAuth;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Models\Connection;

/**
 * The lifecycle: a refresh that fails for good (Authentication) pauses the connection. The pause holds until the owner
 * signs in again, and that sign-in clears it. A temporary failure is retried and keeps the connection sending.
 *
 * MazeSMTP Free sends no alert when a connection pauses (decision 011). The token-failure alert is planned for the separate add-on.
 *
 * Both the refresh job and the send path use this class, so a connection is paused however it fails.
 *
 * @since 1.2.0
 */
final class OAuthLifecycle
{
    public function __construct(
        protected OAuthConnectionState $state,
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
     * connection.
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

        $this->state->pause($connection, self::reasonFor($connection->mailer, $classified['code']));

        return $connection;
    }

    /**
     * Whether a sign-in result carries the refresh token MazeSMTP needs to keep sending without the owner. A sign-in without
     * one is refused before anything is stored: the connection would look signed in and then stop working.
     *
     * @since 1.5.0
     * @param array<string, mixed> $tokens
     */
    public static function keepsSignIn(array $tokens): bool
    {
        return is_string($tokens['refresh_token'] ?? null) && $tokens['refresh_token'] !== '';
    }

    /**
     * The owner signed in again: keep the new tokens, record the result and clear the pause.
     *
     * @since 1.2.0
     * @param array<string, mixed> $tokens
     */
    public function reconnected(Connection $connection, array $tokens): Connection
    {
        $connection = $this->state->storeTokens($connection, $tokens, newSignIn: true);
        $connection = $this->state->recordRefresh($connection, true);

        return $this->state->resume($connection);
    }

    /**
     * The sentence shown in the connection screen, for the provider that owns the connection.
     *
     * @since 1.2.0
     */
    public static function reasonFor(string $mailer, string $code): string
    {
        $expired = $code === OAuthErrorClassifier::EXPIRED;

        if ($mailer === 'microsoft') {
            return $expired
                ? __('The Microsoft sign-in expired or was revoked.', 'maze-smtp')
                : __('Microsoft refused the saved sign-in.', 'maze-smtp');
        }

        return $expired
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
