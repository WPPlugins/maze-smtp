<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Foundation\Bootstrap;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Foundation\Application;
use Illuminate\MazeSmtp\WordPress\Contracts\BootstrapperInterface;
use Illuminate\MazeSmtp\WordPress\Foundation\Plugin;

// Maze-native: optional components, opted into by name (Laravel loads every framework provider)
/**
 * Registers the optional framework components in the synced profile before the plugin's own providers
 * so those can depend on them. A component nobody names is never loaded.
 *
 * @since 0.2.0
 */
class RegisterComponents implements BootstrapperInterface
{
    public function bootstrap(Application $app): void
    {
        /** @var Plugin $plugin */
        $plugin = $app->make('plugin');

        foreach ($plugin->components() as $component) {
            $app->registerComponent($component);
        }
    }
}
