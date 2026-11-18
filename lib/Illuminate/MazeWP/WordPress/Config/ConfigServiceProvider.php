<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Config;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Config\Repository;
use Illuminate\MazeSmtp\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\MazeSmtp\Support\ServiceProvider;

// Maze-native: binds the config repository; Laravel loads configuration in a bootstrapper
/**
 * Binds the plugin's configuration repository (`config`), filled from the PHP files in the plugin's
 * `config/` directory.
 */
class ConfigServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register(): void
    {
        $this->app->singleton('config', function ($app) {
            $loader = new LoadConfiguration($app->configPath());
            return new Repository($loader->load());
        });

        $this->app->instance(Repository::class, $this->app['config']);
    }

    /**
     * Boot the service provider.
     *
     * @return void
     */
    public function boot(): void
    {
        //
    }
}
