<?php
/**
 * Reads which Google account signed in.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\OAuth;

defined('ABSPATH') || exit;

/**
 * The address is shown next to the From address so a mismatch is visible before the first send. Nothing is
 * authorised on the strength of it.
 *
 * @since 1.2.0
 */
final class OAuthAccountIdentity
{
    /**
     * The `email` claim of an OpenID Connect id token. The token arrived in the token endpoint's own TLS response, so
     * its payload is read for display only; its signature is not checked.
     *
     * @since 1.2.0
     *
     * @return string The lower-cased address, or an empty string when the token carries none.
     */
    public static function fromGoogleIdToken(string $idToken): string
    {
        $parts = explode('.', $idToken);
        if (count($parts) < 2) {
            return '';
        }

        $segment = $parts[1];
        $padding = (4 - strlen($segment) % 4) % 4;
        $payload = base64_decode(strtr($segment, '-_', '+/') . str_repeat('=', $padding), true);
        $claims  = $payload === false ? null : json_decode($payload, true);
        $email   = is_array($claims) ? trim((string) ($claims['email'] ?? '')) : '';

        return is_email($email) ? strtolower($email) : '';
    }
}
