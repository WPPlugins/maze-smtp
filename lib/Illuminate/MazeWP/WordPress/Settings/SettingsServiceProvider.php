<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Settings;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Support\ServiceProvider;

// Maze-native: settings in a custom table instead of the Options API
/**
 * Binds the plugin's settings repository, scoped to its slug.
 */
class SettingsServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     */
    public function register(): void
    {
        $this->app->bind(Schema::class, function ($app) {
            return new Schema();
        });

        $this->app->singleton(SettingsRepository::class, function ($app) {
            $plugin = $app->pluginSlug();
            $repo = new SettingsRepository($plugin, $app->make(\Illuminate\MazeSmtp\Database\ConnectionInterface::class));
            // Autoloaded settings are read on the first get(), so resolving the repository costs no query.
            return $repo->deferAutoload();
        });

        $this->app->alias(SettingsRepository::class, 'settings');
    }
}
