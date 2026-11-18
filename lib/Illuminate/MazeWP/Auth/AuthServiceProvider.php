<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Auth;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Auth\Access\Gate;
use Illuminate\MazeSmtp\Support\ServiceProvider;

// Laravel 13.x: Illuminate\Auth\AuthServiceProvider
/**
 * Auth component: model policies resolved through {@see Gate}.
 *
 * Registered through the plugin profile (`Auth`). Plugins register their policies in
 * their own provider's `boot()` with {@see Gate::policy()}.
 */
class AuthServiceProvider extends ServiceProvider
{
    /**
     * Bind the gate for plugins that prefer to resolve it from the container.
     */
    public function register(): void
    {
        $this->app->singleton(Gate::class, function () {
            return new Gate();
        });

        $this->app->alias(Gate::class, 'gate');
    }
}
