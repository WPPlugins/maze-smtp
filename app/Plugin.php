<?php
/**
 * The plugin class: identity and service providers.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\WordPress\Foundation\Plugin as BasePlugin;
use Illuminate\MazeSmtp\WordPress\Contracts\ServiceProviderInterface;

/**
 * Boots MazeSMTP on Illuminate Maze.
 *
 * @since 0.1.0
 */
class Plugin extends BasePlugin
{
    protected string $slug = 'maze-smtp';

    /**
     * Service providers, registered in order.
     *
     * @since 0.1.0
     * @var array<class-string<ServiceProviderInterface>>
     */
    protected array $providers = [
        Providers\AppServiceProvider::class,
        Providers\MailServiceProvider::class,
        Providers\OAuthServiceProvider::class,
        Providers\RouteServiceProvider::class,
        Providers\AdminServiceProvider::class,
        Providers\AbilityServiceProvider::class,
    ];

    /**
     * The framework components this plugin registers: the same list as `extra.illuminate-maze.components` in
     * `composer.json` (a test keeps them equal).
     *
     * The framework reads this list from its sync marker (`vendor/Illuminate/MazeWP/.maze-sync`), a hidden file
     * that has no place in the WordPress.org zip once the copy is namespaced. Declaring the list here lets the
     * release build leave the marker out. FRAMEWORK-PROPOSAL 002: remove when adopted.
     *
     * @since 0.1.0
     * @return list<string>
     */
    public function components(): array
    {
        return ['Admin', 'Auth', 'Console', 'Scheduling'];
    }

    // Migrations are the date-named files in database/Migrations/; activation runs the pending ones. Deactivation
    // (base class) clears the plugin's WP-Cron events; messages waiting for a retry stay in the log and are picked up
    // again after the next activation.
}
