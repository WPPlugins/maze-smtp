<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Validation;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Support\ServiceProvider;

// Laravel 13.x: Illuminate\Validation\ValidationServiceProvider
/**
 * Binds the validation factory.
 */
class ValidationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('validator', function ($app) {
            return new Factory($app);
        });
        $this->app->alias('validator', Factory::class);
    }
}
