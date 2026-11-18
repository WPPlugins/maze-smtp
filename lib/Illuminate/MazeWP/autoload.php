<?php
/**
 * PSR-4 autoloader for the framework classes next to this file.
 *
 * A plugin requires this file once, before it boots. In a plugin it sits at the top of the framework copy
 * (`vendor/Illuminate/MazeWP/autoload.php`, beside the classes); in this repository the classes are in
 * `Illuminate/MazeWP/`. The namespace below is rewritten to the plugin's own (`Illuminate\Maze<Plugin>\`) by
 * `bin/mazemvc sync`, so two plugins on one site never share a class. A plugin that autoloads through Composer
 * maps the same namespace to `vendor/Illuminate/MazeWP/` in its own `composer.json` and does not need this
 * file; use one route, not both.
 *
 * @package Illuminate\MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

(static function (): void {
    $prefix = 'Illuminate\\MazeSmtp\\';
    $base   = is_dir(__DIR__ . '/Illuminate/MazeWP') ? __DIR__ . '/Illuminate/MazeWP/' : __DIR__ . '/';
    $length = strlen($prefix);

    spl_autoload_register(static function (string $class) use ($prefix, $base, $length): void {
        if (strncmp($class, $prefix, $length) !== 0) {
            return;
        }

        $file = $base . str_replace('\\', '/', substr($class, $length)) . '.php';

        if (is_file($file)) {
            require $file;
        }
    });
})();
