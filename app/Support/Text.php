<?php
/**
 * Byte-limited cuts and UTF-8 conversion that work on a host without the mbstring extension.
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

namespace MazeSmtp\Support;

defined('ABSPATH') || exit;

/**
 * WordPress supplies fallbacks for `mb_strlen()` and `mb_substr()` only. Functions such as `mb_strcut()`, `mb_check_encoding()`
 * and `mb_convert_encoding()` are called on hosts that may lack mbstring, so each has a fallback here: the mbstring
 * function when it exists, and otherwise a fallback with the same result for valid input.
 *
 * @since 1.5.0
 */
final class Text
{
    /**
     * The first `$bytes` bytes of `$text`, cut back to a character boundary (as `mb_strcut()` does).
     *
     * @since 1.5.0
     */
    public static function cutBytes(string $text, int $bytes): string
    {
        if (function_exists('mb_strcut')) {
            return mb_strcut($text, 0, $bytes, 'UTF-8');
        }

        // A cut through a character leaves an incomplete sequence, which WordPress strips.
        return wp_check_invalid_utf8(substr($text, 0, $bytes), true);
    }

    /**
     * The text in UTF-8: unchanged when it is already valid UTF-8, converted from `$charset` when it is valid in that
     * charset, and otherwise returned as it is.
     *
     * @since 1.5.0
     */
    public static function toUtf8(string $text, string $charset): string
    {
        if (self::isUtf8($text)) {
            return $text;
        }

        if (function_exists('mb_convert_encoding') && function_exists('mb_check_encoding')) {
            try {
                if (!mb_check_encoding($text, $charset)) {
                    return $text;
                }

                $converted = mb_convert_encoding($text, 'UTF-8', $charset);
            } catch (\ValueError) {
                // An unknown charset name is not a charset the text can be read in.
                return $text;
            }

            return is_string($converted) ? $converted : $text;
        }

        if (function_exists('iconv')) {
            $converted = iconv($charset, 'UTF-8//IGNORE', $text);

            return is_string($converted) && $converted !== '' ? $converted : $text;
        }

        return $text;
    }

    /**
     * Whether `$text` is valid UTF-8.
     *
     * @since 1.5.0
     */
    public static function isUtf8(string $text): bool
    {
        return preg_match('//u', $text) === 1;
    }
}
