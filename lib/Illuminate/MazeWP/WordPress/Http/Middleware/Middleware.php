<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Http\Middleware;

defined('ABSPATH') || exit;

use Closure;
use Illuminate\MazeSmtp\Http\Request;

// Maze-native: Laravel middleware are plain classes with no base class
/**
 * Base class for a plugin's HTTP middleware: `handle()` receives the request and the next layer.
 */
abstract class Middleware
{
    /**
     * Handle an incoming request.
     *
     * @param Request $request The incoming request
     * @param Closure $next The next middleware in the pipeline
     * @return mixed
     */
    abstract public function handle(Request $request, Closure $next): mixed;
}
