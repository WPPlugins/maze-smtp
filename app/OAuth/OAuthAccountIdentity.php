<?php
/**
 * Reads which account signed in: the Google address from the id token, or the Microsoft address from Graph.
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

    /**
     * The address the Microsoft Graph profile reports for the signed-in account: `mail`, else `userPrincipalName`. A
     * failed read gives an empty string. The sign-in still works without it, so a send-only tenant is not blocked
     * (plan 004, choice 10).
     *
     * @since 1.3.0
     */
    public static function fromMicrosoftGraph(string $accessToken, \MazeSmtp\Support\Http\HttpClient $http): string
    {
        if ($accessToken === '') {
            return '';
        }

        $response = $http->get('https://graph.microsoft.com/v1.0/me?$select=mail,userPrincipalName', [
            'timeout' => 10,
            'headers' => ['Authorization' => 'Bearer ' . $accessToken, 'Accept' => 'application/json'],
        ]);
        if ($response->failed() || !$response->successful()) {
            return '';
        }

        $body = $response->json();
        foreach (['mail', 'userPrincipalName'] as $key) {
            $value = trim((string) ($body[$key] ?? ''));
            if ($value !== '' && is_email($value)) {
                return strtolower($value);
            }
        }

        return '';
    }
}
