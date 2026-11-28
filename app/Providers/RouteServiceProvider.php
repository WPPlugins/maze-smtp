<?php
/**
 * REST routing.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Providers;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Auth\Middleware\Authenticate;
use Illuminate\MazeSmtp\Routing\Router;
use Illuminate\MazeSmtp\Support\ServiceProvider;

/**
 * Builds the `maze-smtp/v1` route table from `routes/api.php`; every route, reads included, requires
 * `manage_options` (administrators only in 1.0.0).
 *
 * @since 0.1.0
 */
class RouteServiceProvider extends ServiceProvider
{
    public const NAMESPACE = 'maze-smtp/v1';

    public const CAPABILITY = 'manage_options';

    /**
     * @since 0.1.0
     */
    public function boot(): void
    {
        add_action('rest_api_init', function (): void {
            $this->router()->registerRestRoutes();
        });
    }

    /**
     * @since 0.1.0
     */
    public function router(): Router
    {
        $capability = self::CAPABILITY;
        $this->app->bind(Authenticate::class, static fn (): Authenticate => new Authenticate($capability));

        $router = new Router($this->app);
        $router->setApiNamespace(self::NAMESPACE);
        $router->setDefaultCapability($capability);
        $router->aliasMiddleware('auth', Authenticate::class);

        $routes = maze_smtp()->basePath('routes/api.php');
        // A feature with its own admin endpoints names its route file `*Routes.php` in app/Alerts/; the files load inside
        // the same `auth` group.
        $features = glob(maze_smtp()->basePath('app/Alerts/*Routes.php')) ?: [];
        $router->middleware('auth')->can($capability)->group(function (Router $r) use ($routes, $features): void {
            $router = $r;
            require $routes;
            foreach ($features as $featureRoutes) {
                require $featureRoutes;
            }
        });

        return $router;
    }
}
