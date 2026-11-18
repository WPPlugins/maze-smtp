<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Foundation\Bootstrap;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Foundation\Application;
use Illuminate\MazeSmtp\WordPress\Contracts\BootstrapperInterface;

// Laravel 13.x: Illuminate\Foundation\Bootstrap\BootProviders
/**
 * Boots every registered provider, kernel, component and plugin alike; the last step of a plugin's boot.
 *
 * @since 0.2.0
 */
class BootProviders implements BootstrapperInterface
{
    public function bootstrap(Application $app): void
    {
        $app->boot();
    }
}
