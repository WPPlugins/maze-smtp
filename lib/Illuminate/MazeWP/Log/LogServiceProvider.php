<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Log;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Support\ServiceProvider;

// Laravel 13.x: Illuminate\Log\LogServiceProvider
/**
 * Binds the plugin's {@see LogManager} and the framework {@see Logger} (`log`).
 */
class LogServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     */
    public function register(): void
    {
        $this->app->singleton(LogManager::class, function ($app) {
            return LogManager::fromApplication($app);
        });

        $this->app->singleton(Logger::class, function ($app) {
            return new Logger($app);
        });

        $this->app->alias(Logger::class, 'log');
        $this->app->alias(Logger::class, \Illuminate\MazeSmtp\WordPress\Contracts\LoggerInterface::class);
    }

    // Maze-native: a daily WP-Cron upkeep event, only for a plugin whose wp-config.php constant asks for logging
    /**
     * When the plugin's logging constant is set, keep the protection receipt fresh and the root pruned.
     * An admin request bootstraps the first check so the first entry does not wait a day for cron.
     */
    public function boot(): void
    {
        if (!function_exists('add_action') || !function_exists('wp_next_scheduled')) {
            return;
        }
        /** @var \Illuminate\MazeSmtp\Foundation\Application $app */
        $app = $this->app;
        $slug = $app->pluginSlug();
        if (!\defined(LogManager::constantFor($slug))) {
            return;
        }

        // The manager is resolved only when an event runs, never while the plugin boots.
        $hook = 'maze_' . strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '_', $slug)) . '_log_upkeep';
        add_action($hook, static function () use ($app): void {
            $app->make(LogManager::class)->maintain();
        });
        add_action('admin_init', static function () use ($app): void {
            $logs = $app->make(LogManager::class);
            if ($logs->configured() && !$logs->root()->hasReceipt()) {
                $logs->maintain();
            }
        });
        // Logging that was asked for but cannot write says so, to the people who can fix it, on this plugin's own
        // admin screens only: a plugin's diagnostic does not belong on every other screen of the site.
        add_action('admin_notices', static function () use ($app, $slug): void {
            if (!function_exists('current_user_can') || !current_user_can('manage_options')) {
                return;
            }
            $screen = function_exists('get_current_screen') ? get_current_screen() : null;
            if ($screen === null || !str_contains((string) $screen->id, $slug)) {
                return;
            }
            $logs = $app->make(LogManager::class);
            $problem = $logs->problem();
            if ($problem === null) {
                return;
            }
            printf(
                '<div class="notice notice-warning"><p><strong>%1$s:</strong> file logging is switched on (%2$s) but nothing is written: %3$s. Deny web access to %4$s in the server configuration; if the server already does and the site cannot test itself, add <code>define(\'%5$s\', true);</code> to wp-config.php.</p></div>',
                esc_html($app->pluginSlug()),
                esc_html($logs->constantName()),
                esc_html($problem),
                esc_html($logs->root()->path()),
                esc_html($logs->trustConstantName())
            );
        });
        if (!wp_next_scheduled($hook)) {
            wp_schedule_event(time() + 300, 'daily', $hook);
        }
    }
}
