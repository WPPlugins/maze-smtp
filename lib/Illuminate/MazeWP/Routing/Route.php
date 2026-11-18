<?php

declare (strict_types = 1);

namespace Illuminate\MazeSmtp\Routing;

defined('ABSPATH') || exit;

// Laravel 13.x: Illuminate\Routing\Route
/**
 * One REST route of the plugin: method, URI, action, middleware and the permission WordPress checks before
 * the action runs.
 */
class Route {
    /**
     * The HTTP method.
     */
    protected string $method;

    /**
     * The route URI.
     */
    protected string $uri;

    /**
     * The route action.
     *
     * @var array<string, mixed>
     */
    protected array $action;

    /**
     * The route middleware.
     *
     * @var array<string>
     */
    protected array $middlewareList = [];

    /**
     * The route name.
     */
    protected ?string $name = null;

    /**
     * The route permission.
     */
    protected mixed $permission = null;

    /**
     * Whether the route takes writes from anyone (see {@see public()}).
     *
     * @since 0.2.0
     */
    protected bool $public = false;

    /**
     * Callback invoked when the route mutates.
     */
    protected ?\Closure $onChange = null;

    /**
     * Create a new route instance.
     *
     * @param array<string, mixed> $action
     */
    public function __construct(string $method, string $uri, array $action,  ? \Closure $onChange = null) {
        $this->method   = $method;
        $this->uri      = $uri;
        $this->action   = $action;
        $this->onChange = $onChange;
    }

    /**
     * Set the route name.
     */
    public function name(string $name): static
    {
        $this->name = $name;
        $this->sync();
        return $this;
    }

    // Differs from Laravel: a POST, PUT, PATCH or DELETE route with no permission and no `auth` middleware is refused unless it is marked public
    /**
     * Let anyone call this route, writes included, when it has no permission and no `auth` middleware.
     *
     * Reads (GET, HEAD, OPTIONS) are public without it. A write route marked public must check its caller
     * itself, for example a webhook verifying its payload signature.
     *
     * @since 0.2.0
     */
    public function public(): static
    {
        $this->public = true;
        $this->sync();
        return $this;
    }

    /**
     * Add middleware to the route.
     */
    public function middleware(string | array | \Closure $middleware): static
    {
        $this->middlewareList = array_merge(
            $this->middlewareList,
            is_array($middleware) ? $middleware : [$middleware]
        );
        $this->sync();
        return $this;
    }

    /**
     * Remove middleware from the route — including middleware a wrapping
     * group() already applied. A route registered inside a group has no
     * other way to opt out of that group's middleware (e.g. a public
     * provider-webhook endpoint declared inside a group that requires 'auth'
     * for everything else). Removing 'auth' also makes the route {@see public()}.
     */
    public function withoutMiddleware(string | array $middleware): static
    {
        $remove = (array) $middleware;
        $this->middlewareList = array_values(array_filter($this->middlewareList, static fn (mixed $entry): bool => !in_array($entry, $remove, true)));
        if (in_array('auth', $remove, true)) {
            $this->public = true;
        }
        $this->sync();
        return $this;
    }

    /**
     * Set the permission callback or capability.
     */
    public function permission(string | \Closure $permission): static
    {
        $this->permission = $permission;
        $this->sync();
        return $this;
    }

    /**
     * Require authentication.
     */
    public function requireAuth(): static
    {
        return $this->middleware('auth');
    }

    /**
     * Require a specific capability.
     */
    public function can(string $capability): static
    {
        $this->permission = $capability;
        $this->sync();
        return $this;
    }

    /**
     * Sync route updates with router storage.
     */
    protected function sync(): void {
        if ($this->onChange !== null) {
            ($this->onChange)($this);
        }
    }

    /**
     * Get the route method.
     */
    public function getMethod(): string {
        return $this->method;
    }

    /**
     * Get the route URI.
     */
    public function getUri(): string {
        return $this->uri;
    }

    /**
     * Get the route action.
     *
     * @return array<string, mixed>
     */
    public function getAction(): array {
        return $this->action;
    }

    /**
     * Get the route name.
     */
    public function getName(): ?string {
        return $this->name;
    }

    /**
     * Get the route middleware.
     *
     * @return array<string>
     */
    public function getMiddleware(): array {
        return $this->middlewareList;
    }

    /**
     * Convert route to array for storage.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return [
            'method'     => $this->method,
            'uri'        => $this->uri,
            'uses'       => $this->action['uses'] ?? null,
            'middleware' => $this->middlewareList,
            'name'       => $this->name,
            'permission' => $this->permission,
            'public'     => $this->public,
        ];
    }
}
