<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Foundation\Providers;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Console\Application;
use Illuminate\MazeSmtp\Database\Console\Migrations\MigrateCommand;
use Illuminate\MazeSmtp\Foundation\Console\EventListCommand;
use Illuminate\MazeSmtp\Support\ServiceProvider;
use Illuminate\MazeSmtp\WordPress\Database\Console\RevisionsTableCommand;

// Laravel 13.x: Illuminate\Foundation\Providers\ArtisanServiceProvider
/**
 * Console component: WP-CLI commands under the plugin's slug.
 *
 * Registered through the plugin profile (`Console`). Binds the console application
 * (namespace = the plugin slug, so two Illuminate Maze plugins never collide) and, when the
 * request runs under WP-CLI, adds the framework's `migrate` and `hooks:list` commands, plus `make:revisions-table` when the plugin selects the
 * `console.generators` feature.
 * Plugins add their own with `ServiceProvider::commands()`.
 */
class ArtisanServiceProvider extends ServiceProvider
{
    /**
     * Register the console application.
     */
    public function register(): void
    {
        $this->app->singleton(Application::class, function ($app) {
            return new Application($app, $app->pluginSlug());
        });

        $this->app->alias(Application::class, 'console');
    }

    /**
     * Add the framework commands when running under WP-CLI.
     */
    public function boot(): void
    {
        $commands = [
            MigrateCommand::class,
            EventListCommand::class,
        ];

        // A migration generator writes PHP into the plugin folder, so it is part of a copy only when the plugin
        // selects the `console.generators` feature.
        if (class_exists(RevisionsTableCommand::class)) {
            $commands[] = RevisionsTableCommand::class;
        }

        $this->commands($commands);
    }
}
