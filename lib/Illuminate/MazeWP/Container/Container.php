<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Container;

defined('ABSPATH') || exit;

use ArrayAccess;
use Closure;
use Illuminate\MazeSmtp\Contracts\Container\BindingResolutionException;
use Illuminate\MazeSmtp\Contracts\Container\CircularDependencyException;
use Illuminate\MazeSmtp\Contracts\Container\Container as ContainerContract;
use Illuminate\MazeSmtp\Contracts\Container\ContextualBindingBuilder as ContextualBindingBuilderContract;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

// Laravel 13.x: Illuminate\Container\Container
/**
 * The plugin's service container: bindings, singletons, contextual bindings, tags and autowiring through
 * reflection. Every plugin has its own; nothing is shared with another plugin's copy of the framework.
 *
 * @implements ArrayAccess<string, mixed>
 */
class Container implements ContainerContract, ArrayAccess
{
    /**
     * The current globally available container instance (if any).
     */
    protected static ?Container $instance = null;

    /**
     * The container's bindings.
     *
     * @var array<string, array{concrete: Closure|string|null, shared: bool}>
     */
    protected array $bindings = [];

    /**
     * The container's shared instances (singletons).
     *
     * @var array<string, mixed>
     */
    protected array $instances = [];

    /**
     * The registered type aliases.
     *
     * @var array<string, string>
     */
    protected array $aliases = [];

    /**
     * The contextual binding map.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $contextual = [];

    /**
     * The stack of classes being built (for circular dependency detection).
     *
     * @var array<string>
     */
    protected array $buildStack = [];

    /** @var list<string> */
    protected array $constructingStack = [];

    /**
     * The registered "before resolving" callbacks.
     *
     * @var array<string, array<Closure>>
     */
    protected array $beforeResolvingCallbacks = [];

    /**
     * The registered "after resolving" callbacks.
     *
     * @var array<string, array<Closure>>
     */
    protected array $afterResolvingCallbacks = [];

    /**
     * The registered tags.
     *
     * @var array<string, array<string>>
     */
    protected array $tags = [];

    /**
     * Abstracts whose resolution is in progress, outermost first (factories and constructors included).
     *
     * @since 0.2.0
     * @var list<string>
     */
    protected array $resolvingStack = [];

    /**
     * Abstracts bound with {@see scoped()}: shared until {@see forgetScopedInstances()}.
     *
     * @since 0.2.0
     * @var array<string, true>
     */
    protected array $scopedInstances = [];

    /**
     * Set the globally available instance of the container.
     */
    public static function setInstance(?Container $container = null): ?Container
    {
        return static::$instance = $container;
    }

    /**
     * Determine whether a globally available container instance has been set.
     *
     * Unlike getInstance(), this never creates one; use it as the "is the
     * application booted?" probe.
     */
    public static function hasInstance(): bool
    {
        return static::$instance !== null;
    }

    /**
     * Get the globally available instance of the container.
     */
    public static function getInstance(): static
    {
        if (static::$instance === null) {
            static::$instance = new static();
        }

        return static::$instance;
    }

    /**
     * {@inheritDoc}
     */
    public function bind(string $abstract, Closure|string|null $concrete = null, bool $shared = false): void
    {
        $this->dropStaleInstances($abstract);
        unset($this->scopedInstances[$abstract]);

        if ($concrete === null) {
            $concrete = $abstract;
        }

        if (!$concrete instanceof Closure) {
            $concrete = $this->getClosure($abstract, $concrete);
        }

        $this->bindings[$abstract] = [
            'concrete' => $concrete,
            'shared' => $shared,
        ];
    }

    /**
     * Get the Closure to be used when building a type.
     */
    protected function getClosure(string $abstract, string $concrete): Closure
    {
        return function (Container $container, array $parameters = []) use ($abstract, $concrete) {
            if ($abstract === $concrete) {
                return $container->build($concrete, $parameters);
            }

            return $container->resolve($concrete, $parameters);
        };
    }

    /**
     * {@inheritDoc}
     */
    public function singleton(string $abstract, Closure|string|null $concrete = null): void
    {
        $this->bind($abstract, $concrete, true);
    }

    /**
     * {@inheritDoc}
     */
    /**
     * Register a binding shared until {@see forgetScopedInstances()}: one object per request or queue job.
     *
     * @since 0.2.0
     */
    public function scoped(string $abstract, Closure|string|null $concrete = null): void
    {
        $this->singleton($abstract, $concrete);
        $this->scopedInstances[$abstract] = true;
    }

    /**
     * Drop the objects of every {@see scoped()} binding; the next make() builds fresh ones.
     *
     * @since 0.2.0
     */
    public function forgetScopedInstances(): void
    {
        foreach (array_keys($this->scopedInstances) as $abstract) {
            unset($this->instances[$abstract]);
        }
    }

    public function instance(string $abstract, mixed $instance): mixed
    {
        // The name now means this object, not whatever it was an alias of.
        unset($this->aliases[$abstract]);

        $this->instances[$abstract] = $instance;

        return $instance;
    }

    /**
     * {@inheritDoc}
     */
    public function make(string $abstract, array $parameters = []): mixed
    {
        return $this->resolve($abstract, $parameters);
    }

    /**
     * Resolve the given type from the container.
     *
     * @param string $abstract
     * @param array<array-key, mixed> $parameters
     * @return mixed
     */
    protected function resolve(string $abstract, array $parameters = []): mixed
    {
        $abstract = $this->getAlias($abstract);

        // A contextual binding or per-call parameters give this resolution its own object: it must neither
        // come from the shared instance nor replace it.
        $contextual           = $this->getContextualConcrete($abstract);
        $hasContextual = $this->hasContextualBinding($abstract);
        $needsContextualBuild = $parameters !== [] || $hasContextual;

        if (!$needsContextualBuild && array_key_exists($abstract, $this->instances)) {
            return $this->instances[$abstract];
        }

        // Covers binding chains, closure factories, a constructor body that calls make() and resolving
        // callbacks: any path that needs this abstract again before it exists is a loop.
        if (in_array($abstract, $this->resolvingStack, true)) {
            throw new CircularDependencyException(sprintf(
                'Circular dependency while resolving [%s]: %s.',
                $abstract, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
                implode(' -> ', [...$this->resolvingStack, $abstract]) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            ));
        }

        $this->resolvingStack[] = $abstract;
        try {
            $this->fireBeforeResolvingCallbacks($abstract, $parameters);

            if ($hasContextual && !$contextual instanceof Closure && !is_string($contextual)) {
                // give() was handed a ready object.
                $object = $contextual;
            } else {
                $concrete = $contextual ?? $this->getConcrete($abstract);
                $object   = $this->isBuildable($concrete, $abstract)
                    ? $this->build($concrete, $parameters)
                    : $this->make($concrete, $parameters);
            }

            // Cache before the callbacks run so one that asks for this service gets the instance being
            // resolved (Laravel's order); a callback that throws un-caches it so the failure is not sticky.
            $cached = !$needsContextualBuild && $this->isShared($abstract);
            if ($cached) {
                $this->instances[$abstract] = $object;
            }
            try {
                $this->fireAfterResolvingCallbacks($abstract, $object);
            } catch (\Throwable $e) {
                if ($cached) {
                    unset($this->instances[$abstract]);
                }
                throw $e;
            }
        } finally {
            array_pop($this->resolvingStack);
        }

        return $object;
    }

    /**
     * Get the concrete type for a given abstract.
     */
    protected function getConcrete(string $abstract): Closure|string
    {
        if (isset($this->bindings[$abstract])) {
            return $this->bindings[$abstract]['concrete'];
        }

        return $abstract;
    }

    /**
     * The contextual binding for an abstract (or a `$parameter` name) inside the class being built, if any.
     *
     * @since 0.2.0
     *
     * @param string $abstract Abstract type, or `$name` for a primitive parameter.
     * @return mixed Null when there is none.
     */
    protected function getContextualConcrete(string $abstract): mixed
    {
        if ($this->buildStack === []) {
            return null;
        }

        return $this->contextual[end($this->buildStack)][$abstract] ?? null;
    }

    protected function hasContextualBinding(string $abstract): bool
    {
        return $this->buildStack !== [] && array_key_exists($abstract, $this->contextual[end($this->buildStack)] ?? []);
    }

    /**
     * Determine if the given concrete is buildable.
     */
    protected function isBuildable(Closure|string $concrete, string $abstract): bool
    {
        return $concrete === $abstract || $concrete instanceof Closure;
    }

    /**
     * Instantiate a concrete instance of the given type.
     *
     * @param Closure|string $concrete
     * @param array<array-key, mixed> $parameters
     * @return mixed
     * @throws BindingResolutionException
     */
    public function build(Closure|string $concrete, array $parameters = []): mixed
    {
        if ($concrete instanceof Closure) {
            return $concrete($this, $parameters);
        }

        try {
            $reflector = new ReflectionClass($concrete);
        } catch (ReflectionException $e) {
            throw new BindingResolutionException("Target class [$concrete] does not exist.", 0, $e); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        if (!$reflector->isInstantiable()) {
            throw new BindingResolutionException("Target [$concrete] is not instantiable."); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        if (in_array($concrete, $this->constructingStack, true)) {
            throw new CircularDependencyException(sprintf(
                'Circular dependency while building [%s]: %s.',
                $concrete, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
                implode(' -> ', [...$this->buildStack, $concrete]) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            ));
        }

        $constructor = $reflector->getConstructor();
        if ($constructor === null) {
            return new $concrete();
        }

        // The stack names the class whose dependencies are being resolved (contextual bindings, the
        // circular-dependency check); it is unwound even when a dependency throws.
        $this->buildStack[] = $concrete;
        $this->constructingStack[] = $concrete;
        try {
            $instances = $this->resolveDependencies($constructor->getParameters(), $parameters);
            return $reflector->newInstanceArgs($instances);
        } finally {
            array_pop($this->buildStack);
            array_pop($this->constructingStack);
        }
    }

    /**
     * Resolve all of the dependencies from the ReflectionParameters.
     *
     * @param array<ReflectionParameter> $dependencies
     * @param array<array-key, mixed> $parameters
     * @return array<mixed>
     */
    protected function resolveDependencies(array $dependencies, array $parameters): array
    {
        $results = [];

        $positionals = array_values(array_filter($parameters, 'is_int', ARRAY_FILTER_USE_KEY));
        foreach ($dependencies as $dependency) {
            $name = $dependency->getName();
            $type = $dependency->getType();
            $hasOverride = array_key_exists($name, $parameters) || $positionals !== [];
            if ($hasOverride) {
                if (array_key_exists($name, $parameters)) {
                    $value = $parameters[$name];
                } elseif ($dependency->isVariadic()) {
                    $value = $positionals;
                    $positionals = [];
                } else {
                    $value = array_shift($positionals);
                }
            } elseif ($this->hasContextualBinding('$' . $name)) {
                $value = $this->getContextualConcrete('$' . $name);
                $value = $value instanceof Closure ? $value($this) : $value;
            } elseif ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $type->getName();
                if ($typeName === 'self') {
                    $typeName = ($dependency->getDeclaringClass() ?? throw new BindingResolutionException('Cannot resolve self outside a class.'))->getName();
                } elseif ($typeName === 'parent') {
                    $typeName = (($dependency->getDeclaringClass()?->getParentClass()) ?: throw new BindingResolutionException('Cannot resolve parent without a parent class.'))->getName();
                }
                if ($dependency->isVariadic() && !$this->hasContextualBinding($typeName)) {
                    $value = [];
                } else {
                    try {
                        $value = $this->make($typeName);
                    } catch (BindingResolutionException $e) {
                        // Never hide a broken registered service behind an optional parameter.
                        if ($this->bound($typeName)) {
                            throw $e;
                        }
                        if ($dependency->isDefaultValueAvailable()) {
                            $value = $dependency->getDefaultValue();
                        } elseif ($dependency->allowsNull()) {
                            $value = null;
                        } else {
                            throw $e;
                        }
                    }
                }
            } elseif ($dependency->isVariadic()) {
                $value = [];
            } elseif ($dependency->isDefaultValueAvailable()) {
                $value = $dependency->getDefaultValue();
            } elseif ($type !== null && $dependency->allowsNull()) {
                $value = null;
            } else {
                throw new BindingResolutionException(
                    "Unresolvable dependency [\${$name}] (" . ($type === null ? 'untyped' : (string) $type) . '); supply an explicit or contextual value.' // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
                );
            }
            if ($dependency->isVariadic()) {
                array_push($results, ...(is_array($value) ? array_values($value) : ($value instanceof \Traversable ? iterator_to_array($value, false) : [$value])));
            } else {
                $results[] = $value;
            }
        }

        return $results;
    }

    /**
     * {@inheritDoc}
     */
    public function bound(string $abstract): bool
    {
        return isset($this->bindings[$abstract])
            || array_key_exists($abstract, $this->instances)
            || $this->isAlias($abstract);
    }

    /**
     * Determine if a given string is an alias.
     */
    public function isAlias(string $name): bool
    {
        return isset($this->aliases[$name]);
    }

    /**
     * {@inheritDoc}
     */
    public function alias(string $abstract, string $alias): void
    {
        if ($abstract === $alias) {
            throw new InvalidArgumentException("[$abstract] is aliased to itself."); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        // An alias whose target already leads back to it would make every lookup loop.
        $seen = [$alias => true];
        for ($name = $abstract; isset($this->aliases[$name]); $name = $this->aliases[$name]) {
            if (isset($seen[$name])) {
                break;
            }
            $seen[$name] = true;
        }
        if (isset($seen[$name])) {
            throw new InvalidArgumentException("Aliasing [$alias] to [$abstract] would create an alias cycle."); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        $this->aliases[$alias] = $abstract;
    }

    /**
     * Get the alias for an abstract if available.
     */
    protected function getAlias(string $abstract): string
    {
        // Iterative with a bound, so even an alias map edited behind alias()'s back cannot recurse forever.
        $limit = count($this->aliases) + 1;
        while (isset($this->aliases[$abstract]) && $limit-- > 0) {
            $abstract = $this->aliases[$abstract];
        }

        return $abstract;
    }

    /**
     * Determine if a given type is shared (singleton).
     */
    protected function isShared(string $abstract): bool
    {
        return array_key_exists($abstract, $this->instances)
            || (isset($this->bindings[$abstract]['shared']) && $this->bindings[$abstract]['shared'] === true);
    }

    /**
     * Drop stale instances when rebinding.
     */
    protected function dropStaleInstances(string $abstract): void
    {
        unset($this->instances[$abstract], $this->aliases[$abstract]);
    }

    /**
     * {@inheritDoc}
     */
    public function call(callable|array|string $callback, array $parameters = []): mixed
    {
        if (is_string($callback) && str_contains($callback, '@')) {
            [$class, $method] = explode('@', $callback, 2);
            $callback = [$class, $method !== '' ? $method : '__invoke'];
        } elseif (is_string($callback) && str_contains($callback, '::')) {
            $callback = explode('::', $callback, 2);
        }

        if (is_array($callback)) {
            $reflector = new ReflectionMethod($callback[0], $callback[1]);
        } elseif (is_object($callback) && !$callback instanceof Closure) {
            $reflector = new ReflectionMethod($callback, '__invoke');
        } else {
            $reflector = new ReflectionFunction(is_string($callback) ? $callback : Closure::fromCallable($callback));
        }

        // Resolve the receiver before entering its method context, so its constructor has its own context.
        if (is_array($callback) && is_string($callback[0]) && !$reflector->isStatic()) {
            $callback[0] = $this->make($callback[0]);
        }
        $context = $reflector instanceof ReflectionMethod ? $reflector->getDeclaringClass()->getName() : null;
        if ($context !== null) {
            $this->buildStack[] = $context;
        }
        try {
            $dependencies = $this->resolveDependencies($reflector->getParameters(), $parameters);
            return call_user_func_array($callback, $dependencies);
        } finally {
            if ($context !== null) {
                array_pop($this->buildStack);
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function when(string|array $concrete): ContextualBindingBuilderContract
    {
        $aliases = [];

        foreach ((array) $concrete as $c) {
            $aliases[] = $this->getAlias($c);
        }

        return new ContextualBindingBuilder($this, $aliases);
    }

    /**
     * Add a contextual binding to the container.
     *
     * @param string $concrete The concrete class
     * @param string $abstract The abstract class/interface needed
     * @param mixed $implementation The implementation to provide
     */
    public function addContextualBinding(string $concrete, string $abstract, mixed $implementation): void
    {
        $this->contextual[$concrete][$this->getAlias($abstract)] = $implementation;
    }

    /**
     * Tag a set of bindings with a given tag.
     *
     * @param array<string>|string $abstracts
     * @param array<string>|string $tags
     */
    public function tag(array|string $abstracts, array|string $tags): void
    {
        $tags = (array) $tags;

        foreach ($tags as $tag) {
            if (!isset($this->tags[$tag])) {
                $this->tags[$tag] = [];
            }

            foreach ((array) $abstracts as $abstract) {
                $this->tags[$tag][] = $abstract;
            }
        }
    }

    /**
     * Resolve all of the bindings for a given tag.
     *
     * @param string $tag
     * @return iterable<mixed>
     */
    public function tagged(string $tag): iterable
    {
        if (!isset($this->tags[$tag])) {
            return [];
        }

        return array_map(fn (string $abstract) => $this->make($abstract), $this->tags[$tag]);
    }

    /**
     * {@inheritDoc}
     */
    public function beforeResolving(string $abstract, ?Closure $callback = null): void
    {
        if ($callback !== null) {
            $this->beforeResolvingCallbacks[$abstract][] = $callback;
        }
    }

    /**
     * Fire all of the before resolving callbacks.
     *
     * @param string $abstract
     * @param array<array-key, mixed> $parameters
     */
    protected function fireBeforeResolvingCallbacks(string $abstract, array $parameters): void
    {
        foreach ($this->beforeResolvingCallbacks[$abstract] ?? [] as $callback) {
            $callback($abstract, $parameters, $this);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function afterResolving(string $abstract, ?Closure $callback = null): void
    {
        if ($callback !== null) {
            $this->afterResolvingCallbacks[$abstract][] = $callback;
        }
    }

    /**
     * Fire all of the after resolving callbacks.
     *
     * @param string $abstract
     * @param mixed $object
     */
    protected function fireAfterResolvingCallbacks(string $abstract, mixed $object): void
    {
        foreach ($this->afterResolvingCallbacks[$abstract] ?? [] as $callback) {
            $callback($object, $this);
        }
    }

    /**
     * Register a resolving callback (alias for afterResolving).
     */
    public function resolving(string $abstract, ?Closure $callback = null): void
    {
        $this->afterResolving($abstract, $callback);
    }

    /**
     * {@inheritDoc}
     */
    public function flush(): void
    {
        $this->aliases = [];
        $this->bindings = [];
        $this->instances = [];
        $this->contextual = [];
        $this->beforeResolvingCallbacks = [];
        $this->afterResolvingCallbacks = [];
        $this->tags = [];
        $this->buildStack = [];
        $this->constructingStack = [];
        $this->resolvingStack = [];
        $this->scopedInstances = [];
    }

    /**
     * {@inheritDoc}
     */
    public function has(string $id): bool
    {
        return $this->bound($id);
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $id): mixed
    {
        try {
            return $this->make($id);
        } catch (BindingResolutionException $e) {
            if ($this->has($id) || class_exists($id)) {
                throw $e;
            }

            throw new EntryNotFoundException($id, 0, $e); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }
    }

    /**
     * Determine if the given offset exists.
     *
     * @param string $offset
     */
    public function offsetExists(mixed $offset): bool
    {
        return $this->bound($offset);
    }

    /**
     * Get the value at the given offset.
     *
     * @param string $offset
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->make($offset);
    }

    /**
     * Set the value at the given offset.
     *
     * @param string $offset
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->bind($offset, $value instanceof Closure ? $value : fn () => $value);
    }

    /**
     * Unset the value at the given offset.
     *
     * @param string $offset
     */
    public function offsetUnset(mixed $offset): void
    {
        unset($this->bindings[$offset], $this->instances[$offset], $this->aliases[$offset], $this->scopedInstances[$offset]);
    }

    /**
     * Dynamically access container services.
     */
    public function __get(string $key): mixed
    {
        return $this[$key];
    }

    /**
     * Dynamically set container services.
     */
    public function __set(string $key, mixed $value): void
    {
        $this[$key] = $value;
    }
}
