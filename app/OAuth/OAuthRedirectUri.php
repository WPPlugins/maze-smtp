<?php
/**
 * The redirect address registered in the owner's Google Cloud client.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\OAuth;

defined('ABSPATH') || exit;

/**
 * Google sends the owner back to the MazeSMTP relay, which forwards the code and state to this site. The address is
 * the one the owner pastes into Google Cloud under "Authorized redirect URIs".
 *
 * A `MAZE_SMTP_GOOGLE_OAUTH_REDIRECT_URI` constant in `wp-config.php` replaces it, for a site that runs its own relay.
 *
 * @since 1.2.0
 */
final class OAuthRedirectUri
{
    /** The hosted relay for Google. */
    public const RELAY = 'https://oauth.mazesmtp.com/google';

    /** The hosted relay for Microsoft 365. The relay has been live since 2026-12-03 (plan 004, blocker B2). */
    public const MICROSOFT_RELAY = 'https://oauth.mazesmtp.com/microsoft';

    /**
     * @since 1.2.0
     */
    public static function google(): string
    {
        if (defined('MAZE_SMTP_GOOGLE_OAUTH_REDIRECT_URI')) {
            $constant = constant('MAZE_SMTP_GOOGLE_OAUTH_REDIRECT_URI');
            if (is_string($constant) && trim($constant) !== '') {
                return trim($constant);
            }
        }

        return self::RELAY;
    }

    /**
     * The address the owner pastes into the Entra app under "Redirect URI (Web)". A
     * `MAZE_SMTP_MICROSOFT_OAUTH_REDIRECT_URI` constant replaces it, for a site that runs its own relay.
     *
     * @since 1.3.0
     */
    public static function microsoft(): string
    {
        if (defined('MAZE_SMTP_MICROSOFT_OAUTH_REDIRECT_URI')) {
            $constant = constant('MAZE_SMTP_MICROSOFT_OAUTH_REDIRECT_URI');
            if (is_string($constant) && trim($constant) !== '') {
                return trim($constant);
            }
        }

        return self::MICROSOFT_RELAY;
    }
}
