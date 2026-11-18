<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Foundation\Bootstrap;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Foundation\Application;
use Illuminate\MazeSmtp\WordPress\Contracts\BootstrapperInterface;
use Illuminate\MazeSmtp\WordPress\Foundation\Plugin;

// Laravel 13.x: Illuminate\Foundation\Bootstrap\RegisterProviders
/**
 * Registers the plugin's service providers (`Plugin::$providers`), in the order listed.
 *
 * @since 0.2.0
 */
class RegisterProviders implements BootstrapperInterface
{
    public function bootstrap(Application $app): void
    {
        /** @var Plugin $plugin */
        $plugin = $app->make('plugin');

        foreach ($plugin->providers() as $provider) {
            $app->register($provider);
        }
    }
}
