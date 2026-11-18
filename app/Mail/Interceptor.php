<?php
/**
 * Takes over wp_mail().
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

/**
 * Hooks `pre_wp_mail`, which core applies after the `wp_mail` filter and before it builds anything. MazeSMTP does
 * not replace the pluggable `wp_mail()` and never touches `active_plugins`.
 *
 * @since 0.1.0
 */
class Interceptor
{
    /** Late, so a plugin that short-circuits `pre_wp_mail` on purpose still wins. */
    public const PRIORITY = 1000;

    public function __construct(protected DeliveryService $delivery)
    {
    }

    public function register(): void
    {
        add_filter('pre_wp_mail', [$this, 'handle'], self::PRIORITY, 2);
    }

    /**
     * @since 0.1.0
     *
     * @param null|bool $return Short-circuit value from an earlier callback.
     * @param mixed     $atts   The filtered `wp_mail()` arguments.
     * @return null|bool
     */
    public function handle($return, $atts)
    {
        if ($return !== null || !is_array($atts)) {
            return $return;
        }

        return $this->delivery->capture(MailMessage::fromAtts($atts));
    }
}
