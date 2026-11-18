<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Contracts;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Foundation\Application;

// Maze-native: a typed contract for the bootstrap steps Laravel runs untyped
/**
 * One step of a plugin's boot: `Plugin::boot()` resolves each step from the container, in the order
 * `Plugin::bootstrappers()` lists them, and runs it through {@see Application::bootstrapWith()}.
 *
 * @since 0.2.0
 */
interface BootstrapperInterface
{
    /**
     * Run the step against the plugin's application.
     */
    public function bootstrap(Application $app): void;
}
