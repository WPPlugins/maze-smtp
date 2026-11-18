<?php
/**
 * PSR-4 autoloader for the plugin's own classes (`MazeSmtp\` in `app/`), so the shipped plugin needs no Composer
 * install. The framework loader is in `lib/Illuminate/MazeWP/autoload.php` in releases and vendor/ in development.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

spl_autoload_register(static function (string $class): void {
    $prefix = 'MazeSmtp\\';

    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $file = dirname(__DIR__) . '/app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

    if (is_file($file)) {
        require $file;
    }
});
