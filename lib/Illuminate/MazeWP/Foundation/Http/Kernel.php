<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Foundation\Http;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Foundation\Application;
use Illuminate\MazeSmtp\Http\Request;
use Illuminate\MazeSmtp\Http\Response;
use Illuminate\MazeSmtp\Routing\Router;

// Laravel 13.x: Illuminate\Foundation\Http\Kernel
/**
 * Declares the plugin's route middleware aliases and groups, registers them on the router, and dispatches a
 * request to the router for entry points other than the REST API.
 */
class Kernel
{
    /**
     * The application implementation.
     */
    protected Application $app;

    /**
     * The router instance.
     */
    protected Router $router;

    /**
     * The application's global HTTP middleware stack.
     */
    protected array $middleware = [];

    /**
     * The application's route middleware groups.
     */
    protected array $middlewareGroups = [
        'web' => [],
        'api' => [],
    ];

    /**
     * The application's route middleware aliases.
     */
    protected array $routeMiddleware = [];

    /**
     * Create a new HTTP kernel instance.
     */
    public function __construct(Application $app, Router $router)
    {
        $this->app = $app;
        $this->router = $router;

        $this->syncMiddlewareToRouter();
    }

    /**
     * Sync middleware to the router.
     */
    protected function syncMiddlewareToRouter(): void
    {
        $this->router->setGlobalMiddleware($this->middleware);
        foreach ($this->routeMiddleware as $key => $middleware) {
            $this->router->aliasMiddleware($key, $middleware);
        }

        foreach ($this->middlewareGroups as $key => $middleware) {
            $this->router->middlewareGroup($key, $middleware);
        }
    }

    /**
     * Handle an incoming HTTP request.
     *
     * Note: In WordPress, this is often handled via hooks,
     * but we can provide this for custom entry points.
     *
     * @since 0.2.0 Runs the global `$middleware`; returns whatever the route or a middleware answered.
     */
    public function handle(Request $request): mixed
    {
        return $this->router->dispatch($request);
    }
}
