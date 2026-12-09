<?php
/**
 * Whether a failed provider request reached the provider.
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

/**
 * A request that failed before it left this server (no DNS, no connection, no TLS) cannot have been accepted, so it is a
 * connection failure and may be retried. Any other transport error, such as a timeout or a reset, may come after the
 * provider accepted the message: its outcome is unknown, so it is neither retried nor sent through another connection.
 *
 * @since 1.5.0
 */
final class NetworkFailure
{
    /** cURL errors raised before the request reached the server: could not resolve, could not connect, TLS, certificate. */
    private const PRE_SEND_CURL_CODES = [6, 7, 35, 60];

    /** The same errors in words, for a message that carries no cURL code. */
    private const PRE_SEND_PHRASES = '/could not resolve host|couldn\'t connect|could not connect|failed to connect|ssl connect|certificate/i';

    /**
     * The failure class for a transport error text.
     *
     * @since 1.5.0
     */
    public static function outcome(string $error): FailureClass
    {
        return self::beforeSend($error) ? FailureClass::Connection : FailureClass::OutcomeUnknown;
    }

    /**
     * The message shown for a transport error. `$error` must already have any credential removed.
     *
     * @since 1.5.0
     */
    public static function explain(string $provider, string $error): string
    {
        if (self::beforeSend($error)) {
            /* translators: 1: the provider's name, 2: the transport error. */
            return sprintf(__('Could not reach %1$s: %2$s', 'maze-smtp'), $provider, $error);
        }

        /* translators: 1: the provider's name, 2: the transport error. */
        return sprintf(__('%1$s did not confirm the message (%2$s). It may already have been sent, so MazeSMTP does not send it again. Check %1$s before you send it again.', 'maze-smtp'), $provider, $error);
    }

    /**
     * Whether the error text describes a request that never left.
     *
     * @since 1.5.0
     */
    public static function beforeSend(string $error): bool
    {
        if (preg_match('/cURL error (\d+)/i', $error, $match) === 1) {
            return in_array((int) $match[1], self::PRE_SEND_CURL_CODES, true);
        }

        return preg_match(self::PRE_SEND_PHRASES, $error) === 1;
    }
}
