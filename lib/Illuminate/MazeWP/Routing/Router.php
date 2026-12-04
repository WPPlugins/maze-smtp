<?php

declare (strict_types = 1);

namespace Illuminate\MazeSmtp\Routing;

defined('ABSPATH') || exit;

use Closure;
use Illuminate\MazeSmtp\Container\Container;
use Illuminate\MazeSmtp\Foundation\Http\FormRequest;
use Illuminate\MazeSmtp\Http\JsonResponse;
use Illuminate\MazeSmtp\Http\Request;
use Illuminate\MazeSmtp\Http\Response;
use Illuminate\MazeSmtp\Validation\ValidationException;

// Laravel 13.x: Illuminate\Routing\Router
/**
 * Registers the plugin's routes on the WordPress REST API under its own namespace and dispatches each
 * request through the route's middleware to its action. Authorization is WordPress's permission callback,
 * which runs before anything else: routes behind `auth` require the default capability unless they declare
 * their own.
 */
class Router {
    /**
     * The container instance.
     */
    protected Container $container;

    /**
     * The registered routes.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    protected array $routes = [];

    /**
     * The route group stack.
     *
     * @var array<array<string, mixed>>
     */
    protected array $groupStack = [];

    /**
     * The current namespace.
     */
    protected string $namespace = '';

    /**
     * The REST API namespace.
     */
    protected string $apiNamespace = 'illuminate-maze/v1';

    /**
     * Registered middleware.
     *
     * @var array<string, string|array<mixed>|Closure>
     */
    protected array $middlewareAliases = [];

    /** @var array<int, string|array<mixed>|Closure> */
    protected array $globalMiddleware = [];

    /** @param array<int, string|array<mixed>|Closure> $middleware */
    public function setGlobalMiddleware(array $middleware): void {
        $this->globalMiddleware = $middleware;
    }

    /**
     * Capability required by routes that use the "auth" middleware but declare
     * no permission of their own. Applies to every HTTP method.
     */
    protected string $defaultCapability = 'manage_options';

    /**
     * Create a new router instance.
     */
    public function __construct(?Container $container = null) {
        $this->container = $container ?? Container::getInstance();
    }

    /**
     * Set the capability required by "auth" routes that declare no permission.
     */
    public function setDefaultCapability(string $capability): static {
        $this->defaultCapability = $capability;

        return $this;
    }

    /**
     * Get the capability required by "auth" routes that declare no permission.
     */
    public function getDefaultCapability(): string {
        return $this->defaultCapability;
    }

    /**
     * Set the REST API namespace.
     */
    public function setApiNamespace(string $namespace): static
    {
        $this->apiNamespace = $namespace;
        return $this;
    }

    /**
     * Get the REST API namespace.
     */
    public function getApiNamespace(): string {
        return $this->apiNamespace;
    }

    /**
     * Register a middleware alias.
     */
    public function aliasMiddleware(string $name, string | Closure $middleware): static
    {
        $this->middlewareAliases[$name] = $middleware;
        return $this;
    }

    /**
     * Register a middleware group.
     */
    public function middlewareGroup(string $name, array $middleware): static
    {
        $this->middlewareAliases[$name] = $middleware;
        return $this;
    }

    /**
     * Register a fallback route (Catch-All) for SPA.
     *
     * @param string|array|Closure $action
     */
    public function fallback(string | array | Closure $action): Route {
        $placeholder = 'fallback_placeholder';
        $uri         = '{' . $placeholder . '}';

        $route = $this->addRoute('GET', $uri, $action);

        // Ensure it matches everything by using a permissive regex for the parameter
        // In WP REST API, we might need a custom regex or handle this via standard WP rewrite rules for non-REST SPA
        // For REST-based SPA (headless), this catches API 404s.
        // For standard WP admin pages, `Core\Admin\Page` handles the mounting.

        return $route;
    }

    /**
     * Register a GET route.
     */
    public function get(string $uri, string | array | Closure $action): Route {
        return $this->addRoute('GET', $uri, $action);
    }

    /**
     * Register a POST route.
     */
    public function post(string $uri, string | array | Closure $action): Route {
        return $this->addRoute('POST', $uri, $action);
    }

    /**
     * Register a PUT route.
     */
    public function put(string $uri, string | array | Closure $action): Route {
        return $this->addRoute('PUT', $uri, $action);
    }

    /**
     * Register a PATCH route.
     */
    public function patch(string $uri, string | array | Closure $action): Route {
        return $this->addRoute('PATCH', $uri, $action);
    }

    /**
     * Register a DELETE route.
     */
    public function delete(string $uri, string | array | Closure $action): Route {
        return $this->addRoute('DELETE', $uri, $action);
    }

    /**
     * Register an OPTIONS route.
     */
    public function options(string $uri, string | array | Closure $action): Route {
        return $this->addRoute('OPTIONS', $uri, $action);
    }

    /**
     * Register a route for multiple methods.
     *
     * @param array<string> $methods
     */
    public function match(array $methods, string $uri, string | array | Closure $action): Route {
        // One route for every method, so ->can(), ->middleware() and ->public() reach all of them.
        return $this->addRoute(array_values(array_unique(array_map('strtoupper', $methods))), $uri, $action);
    }

    /**
     * Register a route that responds to all HTTP methods.
     */
    public function any(string $uri, string | array | Closure $action): Route {
        return $this->match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $uri, $action);
    }

    /**
     * Add a route to the router.
     *
     * @param string|list<string> $method One method, or several sharing one route.
     */
    protected function addRoute(string|array $method, string $uri, string | array | Closure $action): Route {
        $uri     = $this->prefixUri($uri);
        $action  = $this->parseAction($action);
        $methods = (array) $method;

        $store = function (Route $updatedRoute) use ($methods, $uri): void {
            foreach ($methods as $verb) {
                $this->routes[$verb][$uri] = ['method' => $verb] + $updatedRoute->toArray();
            }
        };

        $route = new Route(implode('|', $methods), $uri, $action, $store);

        // Apply group middleware and the group's default permission (a route's
        // own ->can()/->permission() call replaces the latter).
        if (!empty($this->groupStack)) {
            $groupMiddleware = $this->getGroupMiddleware();
            $route->middleware($groupMiddleware);

            $groupPermission = $this->getGroupPermission();
            if ($groupPermission !== null) {
                $route->permission($groupPermission);
            }
        }

        $store($route);

        return $route;
    }

    /**
     * Parse the route action.
     *
     * @return array<string, mixed>
     */
    protected function parseAction(string | array | Closure $action): array {
        if ($action instanceof Closure) {
            return ['uses' => $action];
        }

        if (is_string($action)) {
            return ['uses' => $this->prependNamespace($action)];
        }

        if (isset($action[0], $action[1]) && is_object($action[0]) && is_string($action[1])) {
            $callable = [$action[0], $action[1]];
            if (!is_callable($callable)) {
                throw new \InvalidArgumentException(sprintf('Route action [%s::%s] is not callable.', $action[0]::class, $action[1])); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            }

            return ['uses' => Closure::fromCallable($callable)];
        }

        if (isset($action[0]) && is_string($action[0])) {
            $controller = $this->prependNamespace($action[0]);
            $method     = $action[1] ?? '__invoke';
            return ['uses' => "{$controller}@{$method}"];
        }

        return $action;
    }

    /**
     * Prepend the namespace to a controller name.
     *
     * Skips prepending if:
     * - No namespace is set
     * - Controller starts with '\' (explicit FQCN)
     * - Controller already starts with the current namespace
     * - Controller already exists as a fully-qualified class
     */
    protected function prependNamespace(string $controller): string {
        if (empty($this->namespace)) {
            return $controller;
        }

        // Explicit FQCN with leading backslash
        if (str_starts_with($controller, '\\')) {
            return ltrim($controller, '\\');
        }

        // Already starts with the target namespace
        $ns = rtrim($this->namespace, '\\') . '\\';
        if (str_starts_with($controller, $ns)) {
            return $controller;
        }

        // Class already exists as-is (::class resolution produces FQCN without '\')
        if (class_exists($controller)) {
            return $controller;
        }

        return $ns . $controller;
    }

    /**
     * Get the prefix for URIs.
     */
    protected function prefixUri(string $uri): string {
        $prefix = '';

        foreach ($this->groupStack as $group) {
            if (isset($group['prefix'])) {
                $prefix .= '/' . trim($group['prefix'], '/');
            }
        }

        $uri = trim($uri, '/');
        return $prefix ? trim($prefix . '/' . $uri, '/') : $uri;
    }

    /**
     * Get middleware from all groups.
     *
     * @return array<string>
     */
    protected function getGroupMiddleware(): array {
        $middleware = [];

        foreach ($this->groupStack as $group) {
            if (isset($group['middleware'])) {
                $middleware = array_merge($middleware, (array) $group['middleware']);
            }
        }

        return array_unique($middleware);
    }

    /**
     * Get the permission set on the innermost group that declares one.
     */
    protected function getGroupPermission(): string|Closure|null {
        foreach (array_reverse($this->groupStack) as $group) {
            if (isset($group['permission'])) {
                return $group['permission'];
            }
        }

        return null;
    }

    /**
     * Create a route group.
     *
     * @param array<string, mixed> $attributes
     */
    public function group(array $attributes, Closure $callback): void {
        // Save current namespace
        $previousNamespace = $this->namespace;

        // Update namespace if provided
        if (isset($attributes['namespace'])) {
            $this->namespace = $this->prependNamespace($attributes['namespace']);
        }

        $this->groupStack[] = $attributes;

        // Restored even when the callback throws, so later routes never inherit this group's prefix or permission.
        try {
            $callback($this);
        } finally {
            array_pop($this->groupStack);
            $this->namespace = $previousNamespace;
        }
    }

    /**
     * Create a route group with a prefix.
     */
    public function prefix(string $prefix): RouteGroup {
        return new RouteGroup($this, ['prefix' => $prefix]);
    }

    /**
     * Create a route group with middleware.
     */
    public function middleware(string | array | \Closure $middleware): RouteGroup {
        return new RouteGroup($this, ['middleware' => is_array($middleware) ? $middleware : [$middleware]]);
    }

    /**
     * Create a route group with a namespace.
     */
    public function namespace(string $namespace): RouteGroup {
        return new RouteGroup($this, ['namespace' => $namespace]);
    }

    /**
     * Register routes with WordPress REST API.
     */
    public function registerRestRoutes(): void {
        if (!function_exists('register_rest_route')) {
            return;
        }

        // Downloads (Response::download()) are sent as they are rather than encoded as JSON.
        add_filter('rest_pre_serve_request', [self::class, 'serveDownload'], 10, 2);

        foreach ($this->routes as $method => $routes) {
            foreach ($routes as $uri => $route) {
                $this->registerRestRoute($method, $uri, $route);
            }
        }
    }

    /**
     * Send a download built with {@see Response::download()} as it is. WordPress's REST server has
     * already sent the status and the response's headers; this removes the marker header, prints
     * the bytes and tells the server the request is served. Any other response is left alone.
     *
     * @since 0.2.0
     *
     * @param mixed $served Whether the request was already served.
     * @param mixed $result The response the route returned.
     * @return bool
     */
    public static function serveDownload(mixed $served, mixed $result = null): bool {
        if ($served || !$result instanceof \WP_REST_Response) {
            return (bool) $served;
        }

        // Header names are case-insensitive; a Response may hold them in either case.
        $headers = array_change_key_case((array) $result->get_headers(), CASE_LOWER);
        if (($headers[strtolower(Response::DOWNLOAD_HEADER)] ?? '') !== '1') {
            return false;
        }

        if (!headers_sent()) {
            header_remove(Response::DOWNLOAD_HEADER);
        }

        echo (string) $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a file download sent with its own Content-Type and nosniff; nothing is rendered as HTML.

        return true;
    }

    /**
     * Register a single REST route.
     *
     * @param array<string, mixed> $route
     */
    protected function registerRestRoute(string $method, string $uri, array $route): void {
        // Convert URI parameters to WordPress REST format
        $restUri = preg_replace('/\{(\w+)\}/', '(?P<$1>[^/]+)', $uri);

        register_rest_route($this->apiNamespace, '/' . $restUri, [
            'methods'             => $method,
            'callback'            => function (\WP_REST_Request $wpRequest) use ($route) {
                return $this->handleRestRequest($wpRequest, $route);
            },
            'permission_callback' => function (\WP_REST_Request $wpRequest) use ($route) {
                return $this->checkPermission($wpRequest, $route);
            }
        ]);
    }

    /**
     * Handle a REST API request.
     *
     * @param array<string, mixed> $route
     */
    protected function handleRestRequest(\WP_REST_Request $wpRequest, array $route): mixed {
        // Try to get the exception handler from container
        $handler = null;
        if ($this->container->has(\Illuminate\MazeSmtp\Foundation\Exceptions\Handler::class)) {
            $handler = $this->container->make(\Illuminate\MazeSmtp\Foundation\Exceptions\Handler::class);
        }

        $request = null;
        try {
            // Create our Request from WP_REST_Request
            $request = $this->createRequestFromWpRest($wpRequest);

            $response = $this->runMiddlewareList(
                array_merge($this->globalMiddleware, $route['middleware'] ?? []),
                $request,
                fn (Request $incoming) => $this->callAction($route['uses'], $incoming)
            );

            // Convert response for WordPress
            return $this->convertResponse($response);
        } catch (\Throwable $e) {
            // If we have a handler, let it handle the reporting and rendering
            if ($handler) {
                $handler->report($e);
                return $this->convertResponse(
                    $handler->render($request ?? new Request([], [], [], [], ['REQUEST_URI' => '/wp-json/']), $e)
                );
            }

            // Fallback to manual handling if no handler registered
            if ($e instanceof ValidationException) {
                return $this->convertResponse(
                    JsonResponse::validationError($e->errors(), $e->getMessage())
                );
            }

            if ($e instanceof \Illuminate\MazeSmtp\Auth\Access\AuthorizationException) {
                return $this->convertResponse(JsonResponse::forbidden($e->getMessage()));
            }

            if ($e instanceof \RuntimeException && $e->getCode() === 403) {
                return $this->convertResponse(JsonResponse::forbidden($e->getMessage()));
            }

            if ($e instanceof \RuntimeException) {
                if (
                    str_contains(strtolower($e->getMessage()), 'unauthorized') ||
                    str_contains(strtolower($e->getMessage()), 'forbidden')
                ) {
                    return $this->convertResponse(JsonResponse::forbidden($e->getMessage()));
                }
            }

            if ($e instanceof \RuntimeException && $e->getCode() >= 400 && $e->getCode() < 500) {
                return $this->convertResponse(JsonResponse::error($e->getMessage(), $e->getCode()));
            }

            $this->reportWithoutHandler($e);

            // The message may carry SQL, paths or other internals; only a debugging site shows it, to an administrator.
            $debug = \defined('WP_DEBUG') && WP_DEBUG && \Illuminate\MazeSmtp\Foundation\Exceptions\Handler::detailsAllowed();

            return $this->convertResponse(
                JsonResponse::error($debug && $e->getMessage() !== '' ? $e->getMessage() : 'Internal Server Error', 500)
            );
        }
    }

    /**
     * Report an exception when no error handler is bound: to the `core` log channel when a site has
     * switched it on. The response already carries the message, so nothing else is written.
     *
     * @since 0.2.0
     */
    protected function reportWithoutHandler(\Throwable $e): void {
        try {
            $logger = $this->container->make(\Illuminate\MazeSmtp\Log\Logger::class);
            if ($logger->isEnabled()) {
                $logger->error($e->getMessage(), ['exception' => $e]);
            }
        } catch (\Throwable) {
            // intentionally silent: without a logger there is nowhere of the framework's own to report to.
        }
    }

    /**
     * Create a Request from WP_REST_Request.
     */
    protected function createRequestFromWpRest(\WP_REST_Request $wpRequest): Request {
        return Request::fromWpRest($wpRequest);
    }

    // Differs from Laravel: authorization is WordPress's REST permission callback, run before any middleware; routes behind `auth` need the default capability
    /**
     * Check permission for a route: WordPress's REST permission callback.
     *
     * @since 0.2.0 A `WP_Error` from a permission closure is passed on as the refusal; any result but `true` refuses.
     *
     * @param array<string, mixed> $route
     * @return bool|\WP_Error
     */
    protected function checkPermission(\WP_REST_Request $wpRequest, array $route): mixed {
        return $this->authorizeRoute($route, (string) $wpRequest->get_method(), $wpRequest);
    }

    /**
     * Decide whether a route may run; shared by the REST permission callback and {@see dispatch()}.
     *
     * Order: an explicit permission (capability string or closure), else the router's default capability for a
     * route behind `auth`, else public reads and refused writes unless the route is {@see Route::public()}.
     *
     * @since 0.2.0
     *
     * @param array<string, mixed>   $route     The stored route.
     * @param string                 $method    HTTP method of the request.
     * @param \WP_REST_Request|null $wpRequest What a permission closure receives; without one a closure refuses.
     * @return bool|\WP_Error True to allow; false or a WP_Error to refuse.
     */
    protected function authorizeRoute(array $route, string $method, ?\WP_REST_Request $wpRequest): mixed {
        if (isset($route['permission'])) {
            $permission = $route['permission'];

            if (is_string($permission)) {
                return function_exists('current_user_can') && current_user_can($permission);
            }

            if ($permission instanceof Closure) {
                if ($wpRequest === null) {
                    return false;
                }

                $result = $permission($wpRequest);

                // WordPress's own refusal with a reason and status; anything but a literal true refuses.
                if ($result instanceof \WP_Error) {
                    return $result;
                }

                return $result === true;
            }

            return false;
        }

        // No explicit permission but the route is behind the "auth" middleware: require the
        // router's default capability for every method, reads included. REST runs this callback
        // before the route handler and before our middleware stack, so it is the only place that
        // reliably keeps a logged-in user without the capability away from admin data.
        if ($this->routeUsesAuthMiddleware($route)) {
            return function_exists('current_user_can') && current_user_can($this->defaultCapability);
        }

        // Neither a permission nor `auth`: reads are public, writes only when the route says so with
        // public() or withoutMiddleware('auth') (a webhook that verifies its own payload signature, say).
        if (in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return true;
        }

        return ($route['public'] ?? false) === true;
    }

    /**
     * Whether the route uses the "auth" middleware alias (typically admin REST routes).
     *
     * @param array<string, mixed> $route
     */
    protected function routeUsesAuthMiddleware(array $route): bool
    {
        $stack = array_merge($this->globalMiddleware, $route['middleware'] ?? []);

        return $this->middlewareStackContainsAuth($stack);
    }

    /**
     * @param array<int|string, mixed>|string $middleware
     * @param list<string> $seen
     */
    protected function middlewareStackContainsAuth(array|string $middleware, array $seen = []): bool
    {
        foreach ((array) $middleware as $entry) {
            if ($entry instanceof Closure) {
                continue;
            }
            if (is_array($entry)) {
                if ($this->middlewareStackContainsAuth($entry, $seen)) {
                    return true;
                }
                continue;
            }
            $name = explode(':', (string) $entry, 2)[0];
            if ($name === 'auth' || $name === \Illuminate\MazeSmtp\Auth\Middleware\Authenticate::class) {
                return true;
            }
            if (!in_array($name, $seen, true) && isset($this->middlewareAliases[$name]) && !$this->middlewareAliases[$name] instanceof Closure
                && $this->middlewareStackContainsAuth((array) $this->middlewareAliases[$name], [...$seen, $name])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Flatten aliases/groups once, keeping parameters and rejecting cycles before running the action.
     * @param array<mixed> $middleware
     * @param list<string> $seen
     * @return list<array{string|Closure, list<string>}>
     */
    protected function expandMiddleware(array $middleware, array $seen = []): array {
        $result = [];
        foreach ($middleware as $entry) {
            if (is_array($entry)) {
                array_push($result, ...$this->expandMiddleware($entry, $seen));
                continue;
            }
            if ($entry instanceof Closure) {
                $result[] = [$entry, []];
                continue;
            }
            if (!is_string($entry)) {
                throw new \InvalidArgumentException('Middleware must be a class, alias, group or closure.');
            }
            [$name, $arguments] = array_pad(explode(':', $entry, 2), 2, null);
            if (in_array($name, $seen, true)) {
                throw new \LogicException('Circular middleware alias: ' . implode(' -> ', [...$seen, $name])); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            }
            $parameters = $arguments === null ? [] : explode(',', $arguments);
            if (isset($this->middlewareAliases[$name])) {
                $resolved = $this->expandMiddleware((array) $this->middlewareAliases[$name], [...$seen, $name]);
                // Casting a closure to an array loses it.
                if ($this->middlewareAliases[$name] instanceof Closure) {
                    $resolved = [[$this->middlewareAliases[$name], []]];
                }
                foreach ($resolved as [$handler, $args]) {
                    $result[] = [$handler, array_merge($args, $parameters)];
                }
            } else {
                $result[] = [$name, $parameters];
            }
        }
        return $result;
    }

    /** @deprecated Use runMiddlewareList() with a destination for wrapping middleware. */
    protected function runMiddleware(string|array|Closure $middleware, Request $request): mixed {
        return $this->runMiddlewareList(is_array($middleware) ? $middleware : [$middleware], $request);
    }

    /**
     * Convert a response for WordPress REST API.
     */
    protected function convertResponse(mixed $response): mixed {
        if ($response instanceof JsonResponse) {
            $wp = new \WP_REST_Response($this->normalizeData($response->getData()), $response->getStatusCode());
            foreach ($response->getHeaders() as $name => $value) {
                foreach ((array) $value as $v) {
                    $wp->header((string) $name, (string) $v);
                }
            }

            return $wp;
        }

        if ($response instanceof Response) {
            $wp = new \WP_REST_Response($response->getContent(), $response->getStatusCode());
            foreach ($response->getHeaders() as $name => $value) {
                if (\is_array($value)) {
                    foreach ($value as $v) {
                        $wp->header($name, $v);
                    }
                } else {
                    $wp->header($name, $value);
                }
            }

            return $wp;
        }

        if ($response instanceof \WP_REST_Response || $response instanceof \WP_Error) {
            return $response;
        }

        if (is_array($response) || is_object($response)) {
            return new \WP_REST_Response($this->normalizeData($response));
        }

        return $response;
    }

    /**
     * Turn response data into plain arrays and scalars: a JsonSerializable (model, resource, collection,
     * paginator) becomes what it declares, so nothing is sent from an object's public properties.
     *
     * @since 0.2.0
     */
    protected function normalizeData(mixed $data, int $depth = 0): mixed {
        if ($depth > 64) {
            throw new \OverflowException('Response data exceeds the maximum nesting depth.');
        }
        if ($data instanceof \JsonSerializable) {
            return $this->normalizeData($data->jsonSerialize(), $depth + 1);
        }

        if (is_array($data)) {
            return array_map(fn (mixed $value): mixed => $this->normalizeData($value, $depth + 1), $data);
        }

        return $data;
    }

    /**
     * Get all registered routes.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function getRoutes(): array {
        return $this->routes;
    }

    /**
     * Clear all routes.
     */
    public function flush(): void {
        $this->routes     = [];
        $this->groupStack = [];
        $this->globalMiddleware = [];
        $this->middlewareAliases = [];
    }

    /**
     * Register a resourceful route for a controller.
     *
     * Creates standard CRUD routes:
     * - GET    /resource          -> index
     * - GET    /resource/{id}     -> show
     * - POST   /resource          -> store
     * - PUT    /resource/{id}     -> update
     * - DELETE /resource/{id}     -> destroy
     *
     * @param array<string>|null $only Limit to specific actions
     * @param array<string>|null $except Exclude specific actions
     */
    public function resource(string $name, string $controller, ?array $only = null, ?array $except = null): void {
        $resourceRoutes = [
            'index'   => ['GET', $name],
            'show'    => ['GET', $name . '/(?P<id>\d+)'],
            'store'   => ['POST', $name],
            'update'  => ['PUT', $name . '/(?P<id>\d+)'],
            'destroy' => ['DELETE', $name . '/(?P<id>\d+)']
        ];

        foreach ($resourceRoutes as $action => $route) {
            // Apply only/except filters
            if ($only !== null && !in_array($action, $only, true)) {
                continue;
            }
            if ($except !== null && in_array($action, $except, true)) {
                continue;
            }

            [$method, $uri] = $route;
            $this->addRoute($method, $uri, [$controller, $action]);
        }
    }

    /**
     * Register an API resource (same as resource but without create/edit form routes).
     *
     * @param array<string>|null $only
     * @param array<string>|null $except
     */
    public function apiResource(string $name, string $controller, ?array $only = null, ?array $except = null): void {
        $this->resource($name, $controller, $only, $except);
    }

    /**
     * Invoke a route action (closure or "Controller@method") with the request injected.
     *
     * A parameter type-hinted with a FormRequest subclass receives a copy of the current
     * request that has been authorized and validated first; the exceptions that raises are
     * left to the caller (Error\Handler in the REST path).
     *
     * @param Closure|string $action
     */
    protected function callAction(Closure|string $action, Request $request): mixed {
        if ($action instanceof Closure) {
            $reflector = new \ReflectionFunction($action);

            return $this->container->call($action, $this->actionParameters($reflector, $request));
        }

        [$controller, $method] = str_contains($action, '@') ? explode('@', $action, 2) : [$action, '__invoke'];
        $controllerInstance    = $this->container->make($controller);
        $reflector             = new \ReflectionMethod($controllerInstance, $method);

        return $this->container->call([$controllerInstance, $method], $this->actionParameters($reflector, $request));
    }

    /**
     * Build the named parameters for an action: the plain request plus every FormRequest
     * parameter, created from that request and validated.
     *
     * @return array<string, mixed>
     */
    protected function actionParameters(\ReflectionFunctionAbstract $reflector, Request $request): array {
        $parameters  = ['request' => $request];
        $routeParams = $request->routeParams();

        foreach ($reflector->getParameters() as $parameter) {
            $name = $parameter->getName();
            $type = $parameter->getType();

            // A class parameter: the request (by type, whatever its name), a validated FormRequest, or the container's.
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $class = $type->getName();

                if (is_subclass_of($class, FormRequest::class)) {
                    /** @var FormRequest $formRequest */
                    $formRequest = $class::createFrom($request);
                    $formRequest->validateResolved();
                    $parameters[$name] = $formRequest;
                } elseif (is_a($class, Request::class, true)) {
                    $parameters[$name] = $request;
                }

                continue;
            }

            // A scalar parameter named like a route parameter gets its value, converted to the declared type.
            if (array_key_exists($name, $routeParams)) {
                $parameters[$name] = $this->routeValue($routeParams[$name], $type instanceof \ReflectionNamedType ? $type->getName() : 'mixed');
            }
        }

        return $parameters;
    }

    /**
     * A route parameter converted to an action's scalar type; a value that is not of that type is a 404.
     *
     * @since 0.2.0
     */
    protected function routeValue(mixed $value, string $type): mixed {
        $converted = match ($type) {
            'int'   => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
            'float' => filter_var($value, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE),
            'bool'  => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            'string' => is_scalar($value) ? (string) $value : null,
            default => $value,
        };

        if ($converted === null && $value !== null) {
            throw new \RuntimeException('Not Found', 404);
        }

        return $converted;
    }

    /**
     * Dispatch the request to the appropriate route, outside WordPress's REST server (a custom entry point,
     * {@see \Illuminate\MazeSmtp\Foundation\Http\Kernel::handle()}).
     *
     * The route's permission is checked exactly as the REST permission callback checks it; a refusal throws
     * an AuthorizationException (403) before any middleware or action runs.
     *
     * @since 0.2.0 Checks the route's permission; route parameters are matched by name.
     */
    public function dispatch(Request $request): mixed {
        $method = $request->method();
        // Stored route keys are group-relative and never carry a leading slash
        // (see prefixUri()); match against the same shape.
        $uri = trim($request->path(), '/');

        foreach ($this->routes[$method] ?? [] as $routeUri => $route) {
            $pattern = '#^' . preg_replace('/\{(\w+)\}/', '(?P<$1>[^/]+)', $routeUri) . '$#';

            if (preg_match($pattern, $uri, $matches)) {
                $request->setRouteParams(array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY));

                $allowed = $this->authorizeRoute($route, $method, $this->wpRequestFor($request));
                if ($allowed !== true) {
                    throw new \Illuminate\MazeSmtp\Auth\Access\AuthorizationException();
                }

                return $this->runMiddlewareList(
                    array_merge($this->globalMiddleware, $route['middleware'] ?? []),
                    $request,
                    fn (Request $incoming) => $this->callAction($route['uses'], $incoming)
                );
            }
        }

        throw new \RuntimeException('Route not found', 404);
    }

    /**
     * Run a middleware list (aliases, groups, classes, closures) against a request.
     *
     * @since 0.2.0
     *
     * @param array<int, string|array<mixed>|Closure> $middleware
     * @return mixed True to continue, or the response that stopped the request.
     */
    public function runMiddlewareList(array $middleware, Request $request, ?Closure $destination = null): mixed {
        $next = $destination ?? static fn (Request $request): bool => true;
        foreach (array_reverse($this->expandMiddleware($middleware)) as [$handler, $parameters]) {
            $downstream = $next;
            $next = function (Request $incoming) use ($handler, $parameters, $downstream): mixed {
                $continuation = static fn (?Request $forward = null): mixed => $downstream($forward ?? $incoming);
                if ($handler instanceof Closure) {
                    // Preserve old one-argument prechecks; new closures can wrap the real destination.
                    if ((new \ReflectionFunction($handler))->getNumberOfParameters() < 2) {
                        $answer = $handler($incoming);
                        return $answer === true ? $continuation() : $answer;
                    }
                    return $handler($incoming, $continuation, ...$parameters);
                }
                if (class_exists($handler)) {
                    return $this->container->make($handler)->handle($incoming, $continuation, ...$parameters);
                }
                if ($handler === 'auth') {
                    return $this->container->make(\Illuminate\MazeSmtp\Auth\Middleware\Authenticate::class)->handle($incoming, $continuation);
                }
                throw new \RuntimeException(sprintf('Middleware [%s] is not defined.', $handler)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            };
        }
        return $next($request);
    }

    /**
     * A WordPress REST request mirroring a request, for permission closures on the direct dispatch path.
     */
    protected function wpRequestFor(Request $request): ?\WP_REST_Request {
        if (!class_exists(\WP_REST_Request::class)) {
            return null;
        }

        $wpRequest = new \WP_REST_Request($request->method(), '/' . trim($request->path(), '/'));
        $wpRequest->set_url_params($request->routeParams());
        $wpRequest->set_query_params($request->all());

        return $wpRequest;
    }
}
