<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Foundation\Bootstrap;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\Migrations\Migrator;
use Illuminate\MazeSmtp\Foundation\Application;
use Illuminate\MazeSmtp\WordPress\Contracts\BootstrapperInterface;
use Illuminate\MazeSmtp\WordPress\Foundation\Plugin;

// Maze-native: per-plugin bindings (Laravel has one application, so nothing to bind per plugin)
/**
 * Binds what belongs to this plugin rather than to the framework: the plugin's migration runner, one
 * shared definition for activation, upgrade checks, repair and `wp <plugin-slug> migrate`.
 *
 * `Plugin::boot()` has already bound the plugin itself (`plugin`, `Plugin::class`) and its main file
 * (`plugin.file`), because every step reads them.
 *
 * @since 0.2.0
 */
class RegisterPluginBindings implements BootstrapperInterface
{
    public function bootstrap(Application $app): void
    {
        /** @var Plugin $plugin */
        $plugin = $app->make('plugin');

        $app->singleton(Migrator::class, static fn () => $plugin->migrationRunner());
    }
}
