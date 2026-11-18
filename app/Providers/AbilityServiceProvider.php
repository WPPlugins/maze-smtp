<?php
/**
 * WordPress Abilities (AI tools) provider.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Providers;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Support\ServiceProvider;
use MazeSmtp\AI\Abilities;
use MazeSmtp\Support\Settings;

/**
 * Registers MazeSMTP's abilities with WordPress core AI (WP 6.9+) while the feature switch is on. Below 6.9 or
 * while off, nothing registers and the plugin has no AI surface (RD-08, roadmap 006 §7).
 *
 * @since 1.0.0
 */
class AbilityServiceProvider extends ServiceProvider
{
    /**
     * @since 1.0.0
     */
    public function boot(): void
    {
        // WP 6.9+ only; auto-skip below so older sites are unaffected.
        if (!function_exists('wp_register_ability')) {
            return;
        }

        $settings = $this->app->make(Settings::class);

        if (!$settings->bool('abilities_enabled')) {
            return;
        }

        Abilities::register($settings->bool('abilities_allow_actions'));
    }
}
