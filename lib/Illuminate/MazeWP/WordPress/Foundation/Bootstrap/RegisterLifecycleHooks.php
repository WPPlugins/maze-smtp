<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Foundation\Bootstrap;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Foundation\Application;
use Illuminate\MazeSmtp\WordPress\Contracts\BootstrapperInterface;
use Illuminate\MazeSmtp\WordPress\Foundation\Plugin;

// Maze-native: WordPress plugin lifecycle (activation, deactivation, uninstall, plugins_loaded, init)
/**
 * Connects the plugin to WordPress's lifecycle: `Plugin::activate()` and `deactivate()` to the
 * activation and deactivation hooks of the plugin's main file, the plugin's uninstaller (when it names
 * one) to the uninstall hook, and `onPluginsLoaded()` and `onInit()` to those actions. Deactivation also
 * removes the plugin's WP-Cron events (the scheduler's minute event and the queue's), whatever
 * `deactivate()` does, so a deactivated plugin leaves nothing firing.
 *
 * Does nothing outside WordPress, so a plugin boots in a unit test without stubs.
 *
 * @since 0.2.0
 */
class RegisterLifecycleHooks implements BootstrapperInterface
{
    /**
     * The application being bootstrapped.
     *
     * @since 0.2.0
     */
    protected ?Application $app = null;

    public function bootstrap(Application $app): void
    {
        $this->app = $app;

        if (!function_exists('register_activation_hook')) {
            return;
        }

        /** @var Plugin $plugin */
        $plugin = $app->make('plugin');
        $file   = $plugin->pluginFile();

        register_activation_hook($file, [$plugin, 'activate']);
        register_deactivation_hook($file, [$plugin, 'deactivate']);
        register_deactivation_hook($file, [$this, 'clearScheduledEvents']);

        // WordPress stores the uninstall callback in the database, so it must be a static method.
        $uninstaller = $plugin->uninstallerClass();
        if ($uninstaller !== null && method_exists($uninstaller, 'uninstall')) {
            register_uninstall_hook($file, [$uninstaller, 'uninstall']);
        }

        // Migrations after an update, before the plugin's own plugins_loaded work.
        add_action('plugins_loaded', [$plugin, 'maybeUpgrade'], 5);
        add_action('plugins_loaded', [$plugin, 'onPluginsLoaded']);

        // A site added to a network where the plugin is network-active gets its tables too.
        add_action('wp_initialize_site', function (object $site) use ($plugin, $file): void {
            if (function_exists('is_plugin_active_for_network') && is_plugin_active_for_network(plugin_basename($file))) {
                $plugin->migrateSite((int) ($site->blog_id ?? $site->id ?? 0));
            }
        }, 20);
        add_action('init', [$plugin, 'onInit']);
    }

    /**
     * Remove the plugin's WP-Cron events, whatever their arguments.
     *
     * @since 0.2.0
     */
    public function clearScheduledEvents(): void
    {
        if ($this->app === null || !function_exists('wp_unschedule_hook')) {
            return;
        }

        // WordPress passes `$network_deactivating`: then every site's events go.
        $network = (bool) (func_get_args()[0] ?? false) && function_exists('get_sites') && function_exists('is_multisite') && is_multisite();
        foreach ($network ? get_sites(['fields' => 'ids', 'number' => 0]) : [null] as $siteId) {
            if ($siteId !== null) {
                switch_to_blog((int) $siteId);
            }
            try {
                $slug = $this->app->pluginSlug();
                // Clear both known hook names even when a plugin removed a component since
                // its previous release; old scheduled events must not remain in WP-Cron.
                wp_unschedule_hook($slug . '_schedule_run');
                $key = function_exists('sanitize_key')
                    ? sanitize_key($slug)
                    : strtolower((string) preg_replace('/[^A-Za-z0-9_\-]/', '', $slug));
                wp_unschedule_hook('illuminate_maze_process_queue_' . $key);
            } finally {
                if ($siteId !== null) {
                    restore_current_blog();
                }
            }
        }
    }
}
