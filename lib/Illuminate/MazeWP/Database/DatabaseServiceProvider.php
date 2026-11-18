<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Database;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Cache\DatabaseLock;
use Illuminate\MazeSmtp\Database\Concerns\ManagesTransactions;
use Illuminate\MazeSmtp\Foundation\Application;
use Illuminate\MazeSmtp\Support\ServiceProvider;

// Laravel 13.x: Illuminate\Database\DatabaseServiceProvider
/**
 * Binds the connection manager and the default database driver (`ConnectionInterface`).
 */
class DatabaseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Register the Connection Manager
        $this->app->singleton(DatabaseManager::class, function ($app) {
            $config = [];

            // Try to load database config from the plugin's config directory
            if (method_exists($app, 'configPath')) {
                $configPath = $app->configPath('database.php');
                if (file_exists($configPath)) {
                    $config = require $configPath;
                }
            }

            // Default to MySQL if no config
            if (empty($config)) {
                $config = [
                    'default' => 'mysql',
                    'connections' => [
                        'mysql' => ['driver' => 'mysql'],
                    ],
                ];
            }

            return new DatabaseManager($config);
        });

        // Register the default driver as a singleton
        $this->app->singleton(ConnectionInterface::class, function ($app) {
            return $app->make(DatabaseManager::class)->getDefault();
        });

        // One unit-of-work tracker per application: nested run() calls must see the same depth.
        $this->app->singleton(ManagesTransactions::class, function ($app) {
            return new ManagesTransactions($app->make(ConnectionInterface::class));
        });

        $this->app->singleton(DatabaseLock::class, function ($app) {
            return new DatabaseLock($app->make(ConnectionInterface::class), $app instanceof Application ? $app->pluginSlug() : '');
        });

        // Alias for convenience
        $this->app->alias(DatabaseManager::class, 'db');
        $this->app->alias(ConnectionInterface::class, 'db.driver');
    }
}
