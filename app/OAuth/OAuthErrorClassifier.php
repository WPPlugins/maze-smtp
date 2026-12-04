<?php
/**
 * Sorts a failed Google token refresh into a failure class.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\OAuth;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\FailureClass;

/**
 * Only an `Authentication` result pauses a connection. Every other class is temporary: it is retried,
 * and the connection keeps sending.
 *
 * @since 1.2.0
 */
final class OAuthErrorClassifier
{
    public const EXPIRED         = 'oauth_refresh_expired';
    public const INVALID_GRANT   = 'oauth_refresh_invalid_grant';
    public const RATE_LIMIT      = 'oauth_refresh_rate_limit';
    public const NETWORK_FAILURE = 'oauth_refresh_network_failure';
    public const PROVIDER_ERROR  = 'oauth_refresh_provider_error';
    public const UNKNOWN         = 'oauth_refresh_unknown';

    /** Codes that mean the saved sign-in no longer works and the owner must reconnect. */
    private const EXPIRED_CODES = ['token_revoked', 'refresh_token_revoked', 'token_expired', 'refresh_expired', 'invalid_oauth_token'];

    /** Codes that refuse the grant itself. */
    private const GRANT_CODES = ['invalid_grant', 'invalid_client', 'unauthorized_client', 'access_denied', 'not_authorized', 'grant_revoked'];

    /**
     * @since 1.2.0
     * @return array{code: string, failure: FailureClass, recoverable: bool}
     */
    public static function classify(string $code, string $message = ''): array
    {
        $code    = strtolower(trim($code));
        $message = strtolower(trim($message));

        // AADSTS700082: a Microsoft refresh token expired from inactivity.
        if (in_array($code, self::EXPIRED_CODES, true) || preg_match('/token.*revoked|refresh.*expired|aadsts700082/', $message) === 1) {
            return ['code' => self::EXPIRED, 'failure' => FailureClass::Auth, 'recoverable' => false];
        }

        // AADSTS65001: a Microsoft user or administrator has not consented, so the grant no longer applies.
        if (in_array($code, self::GRANT_CODES, true) || preg_match('/aadsts65001/', $message) === 1) {
            return ['code' => self::INVALID_GRANT, 'failure' => FailureClass::Auth, 'recoverable' => false];
        }

        // AADSTS9002138: Microsoft throttled the request.
        if (preg_match('/rate_?limit|too_many|429|dailylimit|throttl|aadsts9002138/', $code . ' ' . $message) === 1) {
            return ['code' => self::RATE_LIMIT, 'failure' => FailureClass::RateLimited, 'recoverable' => true];
        }

        if (preg_match('/timeout|connection|could not resolve|unreachable/', $code . ' ' . $message) === 1) {
            return ['code' => self::NETWORK_FAILURE, 'failure' => FailureClass::Connection, 'recoverable' => true];
        }

        if (preg_match('/server_error|temporarily_unavailable|\b5\d\d\b/', $code . ' ' . $message) === 1) {
            return ['code' => self::PROVIDER_ERROR, 'failure' => FailureClass::Server, 'recoverable' => true];
        }

        return ['code' => self::UNKNOWN, 'failure' => FailureClass::Unknown, 'recoverable' => true];
    }
}
