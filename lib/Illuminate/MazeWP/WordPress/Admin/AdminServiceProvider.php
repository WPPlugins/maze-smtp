<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Admin;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Support\ServiceProvider;

// Maze-native: WordPress admin menu pages and notices
/**
 * Admin component: binds the admin page and notice builder (`admin`). Registered through
 * the plugin profile (`Admin`).
 */
class AdminServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register(): void
    {
        $this->app->singleton(Admin::class, function ($app) {
            return new Admin($app);
        });

        $this->app->alias(Admin::class, 'admin');
    }
}
