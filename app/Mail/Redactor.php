<?php
/**
 * Masks secrets in logged message bodies.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

/**
 * Redact-then-store: the log shows the body with one-time secrets masked (password-reset and activation keys,
 * tokens in links). The message that is sent is never changed.
 *
 * @since 0.1.0
 */
class Redactor
{
    /** @var list<string> Query parameters whose values are secrets. */
    // WordPress's own one-time links: privacy-request confirmation (confirm_key), recovery mode (rm_token, rm_key).
    public const SECRET_PARAMETERS = ['key', 'token', 'reset_token', 'activation_key', 'auth', 'code', 'otp', 'password', 'pass', 'pwd', 'confirm_key', 'rm_token', 'rm_key'];

    public const MASK = '[redacted]';

    /**
     * @since 0.1.0
     */
    public function redact(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        $redacted = $this->maskParameters($text);

        /**
         * Filters a message body after MazeSMTP masked known secrets and before it is written to the log.
         *
         * @since 0.1.0
         *
         * @param string $redacted The masked body.
         * @param string $text     The body as sent.
         */
        return (string) apply_filters('maze_smtp_redact', $redacted, $text);
    }

    /**
     * Mask credential-like MIME headers and secret query parameters before a message is stored or shown.
     *
     * @since 0.1.0
     */
    public function redactHeaders(string $headers): string
    {
        if ($headers === '') {
            return $headers;
        }

        $lines            = preg_split('/\r\n|\r|\n/', $headers) ?: [];
        $maskContinuation = false;

        foreach ($lines as &$line) {
            if ($maskContinuation && preg_match('/^[ \t]/', $line)) {
                $line = ' [redacted]';
                continue;
            }

            $maskContinuation = false;
            if (preg_match('/^([!#$%&\'*+.^_`|~0-9A-Za-z-]+)\s*:/', $line, $match) && self::isSecretHeader($match[1])) {
                $line             = $match[1] . ': ' . self::MASK;
                $maskContinuation = true;
                continue;
            }

            $line = $this->maskParameters($line);
        }
        unset($line);

        return implode("\r\n", $lines);
    }

    protected static function isSecretHeader(string $name): bool
    {
        return (bool) preg_match(
            '/(?:^|[-_])(?:authorization|auth|api[-_]?key|api[-_]?secret|access[-_]?token|refresh[-_]?token|token|secret|password|credential|cookie|session|nonce|otp)(?:$|[-_])/i',
            $name
        );
    }

    protected function maskParameters(string $text): string
    {
        $parameters = implode('|', array_map(static fn (string $p): string => preg_quote($p, '/'), self::SECRET_PARAMETERS));

        // ?key=… and &amp;key=… in links, up to the next separator, quote, angle bracket or whitespace.
        return (string) preg_replace(
            '/([?&](?:amp;)?(?:' . $parameters . ')=)[^&\s"\'<>]+/i',
            '$1' . self::MASK,
            $text
        );
    }
}
