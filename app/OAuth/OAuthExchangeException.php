<?php
/**
 * Google refused an authorization code or a pasted value.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\OAuth;

defined('ABSPATH') || exit;

/**
 * The message is Google's reason (`error_description`, else `error`), short and safe to show: a wrong client secret,
 * an expired code and a redirect URI mismatch each need a different fix, so the owner needs to see which it was.
 *
 * @since 1.2.0
 */
final class OAuthExchangeException extends \RuntimeException
{
    /**
     * @since 1.2.0
     * @param array<string, mixed> $body Decoded JSON body of a failed token response.
     */
    public static function fromTokenResponse(array $body): ?self
    {
        $description = trim((string) ($body['error_description'] ?? ''));
        $code        = trim((string) ($body['error'] ?? ''));
        if ($description === '' && $code === '') {
            return null;
        }

        $reason = $description !== '' ? $description : $code;
        if ($description !== '' && $code !== '' && !str_contains(strtolower($description), strtolower($code))) {
            $reason = $code . ': ' . $description;
        }

        return new self(mb_substr($reason, 0, 300));
    }
}
