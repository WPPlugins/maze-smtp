<?php
/**
 * Signs and checks the `state` value that travels through the Google connection flow.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\OAuth;

defined('ABSPATH') || exit;

/**
 * The signed state binds a returned authorization code to this site and to one connection. It is an HMAC over the
 * payload with the site's auth salt, valid for ten minutes.
 *
 * @since 1.2.0
 */
final class OAuthState
{
    /** Seconds a state stays valid after it was issued. */
    public const MAX_AGE_SECONDS = 600;

    /**
     * Build a signed state value to send to the provider's authorization endpoint.
     *
     * @since 1.2.0
     */
    public static function encode(int $connectionId, string $provider): string
    {
        $payload = [
            'connection_id' => $connectionId,
            'provider'      => $provider,
            'ts'            => time(),
            'site_url'      => site_url(),
            // Unique per start: two starts in the same second must not produce the same state.
            'nonce'         => wp_generate_uuid4(),
        ];

        $signature = hash_hmac('sha256', (string) wp_json_encode($payload), wp_salt('auth'));

        return base64_encode((string) wp_json_encode(['payload' => $payload, 'sig' => $signature]));
    }

    /**
     * The payload of a state value, or `null` when it is malformed, the signature does not match, or it expired.
     *
     * @since 1.2.0
     * @return array{connection_id: int, provider: string, ts: int, site_url: string}|null
     */
    public static function decode(string $state): ?array
    {
        $raw = base64_decode($state, true);
        if ($raw === false || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['payload'], $decoded['sig']) || !is_array($decoded['payload'])) {
            return null;
        }

        $payload = $decoded['payload'];
        if (!isset($payload['connection_id'], $payload['provider'], $payload['ts']) || !is_string($decoded['sig'])) {
            return null;
        }

        $expected = hash_hmac('sha256', (string) wp_json_encode($payload), wp_salt('auth'));
        if (!hash_equals($expected, $decoded['sig'])) {
            return null;
        }

        $age = time() - (int) $payload['ts'];
        if ($age < 0 || $age > self::MAX_AGE_SECONDS) {
            return null;
        }

        return [
            'connection_id' => (int) $payload['connection_id'],
            'provider'      => (string) $payload['provider'],
            'ts'            => (int) $payload['ts'],
            'site_url'      => (string) ($payload['site_url'] ?? ''),
        ];
    }
}
