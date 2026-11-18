<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Events;

defined('ABSPATH') || exit;

use Closure;
use Illuminate\MazeSmtp\Container\Container;
use Illuminate\MazeSmtp\Foundation\Application;
use Illuminate\MazeSmtp\Contracts\Events\Dispatcher as DispatcherContract;
use Illuminate\MazeSmtp\WordPress\Events\Event;

// Laravel 13.x: Illuminate\Events\Dispatcher
/**
 * The plugin's event bus: listeners, subscribers and wildcard listeners as in Laravel, and every
 * an optional WordPress action bridge. Bridged hooks are prefixed by the owning plugin's slug.
 */
class Dispatcher implements DispatcherContract
{
    /**
     * The IoC container instance.
     */
    protected Container $container;

    /**
     * The registered event listeners.
     *
     * @var array<string, array<int, array{listener: Closure, original: mixed, wildcard: bool}>>
     */
    protected array $listeners = [];

    /**
     * The wildcard listeners.
     *
     * @var array<string, array<int, array{listener: Closure, original: mixed, wildcard: bool}>>
     */
    protected array $wildcards = [];

    /**
     * The registered event subscribers.
     *
     * @var array<string, bool>
     */
    protected array $subscribers = [];

    /**
     * The queue resolver instance.
     */
    protected ?Closure $queueResolver = null;

    /**
     * Create a new event dispatcher instance.
     */
    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? Container::getInstance();
    }

    /**
     * {@inheritDoc}
     */
    public function listen(string|array $events, Closure|string|array $listener): void
    {
        foreach ((array) $events as $event) {
            if (str_contains($event, '*')) {
                $this->setupWildcardListen($event, $listener);
            } else {
                $this->listeners[$event][] = [
                    'listener' => $this->makeListener($listener),
                    'original' => $listener,
                    'wildcard' => false,
                ];
            }
        }
    }

    /**
     * Setup a wildcard listener callback.
     */
    protected function setupWildcardListen(string $event, Closure|string|array $listener): void
    {
        $this->wildcards[$event][] = [
            'listener' => $this->makeListener($listener, true),
            'original' => $listener,
            'wildcard' => true,
        ];
    }

    /**
     * Register a listener to be called once.
     */
    public function once(string $event, Closure|string|array $listener): void
    {
        $wildcard = str_contains($event, '*');
        $callback = $this->makeListener($listener, $wildcard);
        $once = null;
        $once = function ($name, $payload) use ($event, $wildcard, $callback, $listener, &$once) {
            if ($wildcard) {
                $list =& $this->wildcards;
            } else {
                $list =& $this->listeners;
            }
            foreach ($list[$event] ?? [] as $key => $entry) {
                if ($entry['listener'] === $once) {
                    unset($list[$event][$key]);
                }
            }
            if ($this->shouldQueue($listener)) {
                $this->queueListener($listener, $name, $wildcard ? [$name, $payload] : $payload);
                return null;
            }
            return $callback($name, $payload);
        };
        if ($wildcard) {
            $this->wildcards[$event][] = ['listener' => $once, 'original' => $once, 'wildcard' => true];
        } else {
            $this->listeners[$event][] = ['listener' => $once, 'original' => $once, 'wildcard' => false];
        }
    }

    /**
     * Make a listener into a callable.
     */
    protected function makeListener(Closure|string|array $listener, bool $wildcard = false): Closure
    {
        if (is_string($listener)) {
            return $this->createClassListener($listener, $wildcard);
        }

        if (is_array($listener) && isset($listener[0])) {
            return $this->createClassListener($listener, $wildcard);
        }

        return function ($event, $payload) use ($listener, $wildcard) {
            if ($wildcard) {
                return $listener($event, $payload);
            }

            return $listener(...array_values($payload));
        };
    }

    /**
     * Create a class based listener.
     */
    protected function createClassListener(string|array $listener, bool $wildcard): Closure
    {
        return function ($event, $payload) use ($listener, $wildcard) {
            if (is_string($listener)) {
                [$class, $method] = $this->parseClassCallable($listener);
            } else {
                [$class, $method] = $listener;
            }

            $instance = is_object($class) ? $class : $this->container->make($class);

            $method = $method ?? 'handle';

            if ($wildcard) {
                return $instance->{$method}($event, $payload);
            }

            return $instance->{$method}(...array_values($payload));
        };
    }

    /**
     * Parse the class@method callable.
     *
     * @return array{0: string, 1: string}
     */
    protected function parseClassCallable(string $listener): array
    {
        return str_contains($listener, '@')
            ? explode('@', $listener, 2)
            : [$listener, 'handle'];
    }

    /**
     * {@inheritDoc}
     */
    public function subscribe(object|string $subscriber): void
    {
        $subscriberClass = is_string($subscriber) ? $subscriber : get_class($subscriber);

        if (isset($this->subscribers[$subscriberClass])) {
            return;
        }

        $subscriber = is_string($subscriber)
            ? $this->container->make($subscriber)
            : $subscriber;

        $events = $subscriber->subscribe($this);

        if (is_array($events)) {
            foreach ($events as $event => $listeners) {
                foreach ((array) $listeners as $listener) {
                    if (is_string($listener) && method_exists($subscriber, $listener)) {
                        $this->listen($event, [$subscriber, $listener]);
                    } else {
                        $this->listen($event, $listener);
                    }
                }
            }
        }
        $this->subscribers[$subscriberClass] = true;
    }

    // Differs from Laravel: every event is also fired as a WordPress action, so other plugins can hook it
    /**
     * {@inheritDoc}
     */
    public function dispatch(object|string $event, mixed $payload = [], bool $halt = false): ?array
    {
        // Get the event name
        [$event, $payload] = $this->parseEventAndPayload($event, $payload);

        $responses = [];

        foreach ($this->getListeners($event) as $listenerData) {
            $listener = $listenerData['listener'];
            $original = $listenerData['original'];

            // Check if listener class implements ShouldQueue
            if ($this->shouldQueue($original)) {
                $this->queueListener($original, $event, $listenerData['wildcard'] ? [$event, $payload] : $payload);
                continue;
            }

            $response = $listener($event, $payload);

            // If the event is propagation stopped, stop here
            if (isset($payload[0]) && $payload[0] instanceof Event && $payload[0]->isPropagationStopped()) {
                break;
            }

            // If halting and we have a response, return immediately
            if ($halt && $response !== null) {
                return [$response];
            }

            // Add response if it's not null
            if ($response !== null) {
                $responses[] = $response;
            }
        }

        // Also fire WordPress action if available
        if (!isset($payload[0]) || !$payload[0] instanceof Event || !$payload[0]->isPropagationStopped()) {
            $this->fireWordPressAction($event, $payload);
        }

        return $halt ? null : $responses;
    }

    /**
     * Determine if the listener should be queued.
     */
    protected function shouldQueue(mixed $listener): bool
    {
        if (is_string($listener)) {
            [$class] = $this->parseClassCallable($listener);
            return is_subclass_of($class, \Illuminate\MazeSmtp\Contracts\Queue\ShouldQueue::class);
        }

        if (is_array($listener) && isset($listener[0])) {
            return is_a($listener[0], \Illuminate\MazeSmtp\Contracts\Queue\ShouldQueue::class, true);
        }

        return false;
    }

    /**
     * Queue the listener.
     *
     * Uses the queue resolver when one was set, otherwise the `queue` binding of the Queue
     * component. When neither exists (the plugin did not register the component) dispatching
     * fails: a queued listener cannot run inline, and dropping it would lose the work silently.
     *
     * @since 0.2.0 Throws without a queue; before, the listener was skipped.
     */
    protected function queueListener(mixed $listener, string $event, array $payload): void
    {
        $connection = $this->resolveQueue();

        if ($connection === null) {
            throw new \LogicException(sprintf(
                'The listener for [%s] implements ShouldQueue, but the plugin has no queue: add "Queue" to extra.illuminate-maze.components.',
                $event // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            ));
        }

        if (is_string($listener)) {
            [$class, $method] = $this->parseClassCallable($listener);
        } else {
            [$class, $method] = $listener;
        }

        if (!is_string($class)) {
            throw new \InvalidArgumentException('Queued listeners must use a class name; supplied object state cannot be restored by a worker.');
        }
        $connection->push(new \Illuminate\MazeSmtp\Queue\CallQueuedHandler(
            $class,
            $method,
            $payload
        ));
    }

    /**
     * The queue connection queued listeners are pushed to, if the Queue component is available.
     */
    protected function resolveQueue(): ?object
    {
        if ($this->queueResolver) {
            return call_user_func($this->queueResolver);
        }

        if ($this->container->bound('queue')) {
            return $this->container->make('queue');
        }

        return null;
    }

    /**
     * Parse the given event and payload and prepare them.
     *
     * @return array{0: string, 1: array<mixed>}
     */
    protected function parseEventAndPayload(object|string $event, mixed $payload): array
    {
        if (is_object($event)) {
            return [get_class($event), [$event]];
        }

        return [$event, (array) $payload];
    }

    /**
     * Get all listeners for a given event.
     *
     * @return array<array{listener: Closure, original: mixed, wildcard: bool}>
     */
    public function getListeners(string $eventName): array
    {
        $listeners = array_merge(
            $this->listeners[$eventName] ?? [],
            $this->getWildcardListeners($eventName)
        );

        return $listeners;
    }

    /**
     * Get the wildcard listeners for the event.
     *
     * @return array<array{listener: Closure, original: mixed, wildcard: bool}>
     */
    protected function getWildcardListeners(string $eventName): array
    {
        $wildcards = [];

        foreach ($this->wildcards as $key => $listeners) {
            if ($this->wildcardMatches($key, $eventName)) {
                $wildcards = array_merge($wildcards, $listeners);
            }
        }

        return $wildcards;
    }

    /**
     * Determine if a wildcard pattern matches an event name.
     */
    protected function wildcardMatches(string $pattern, string $eventName): bool
    {
        $pattern = preg_quote($pattern, '#');
        $pattern = str_replace('\*', '.*', $pattern);

        return (bool) preg_match('#^' . $pattern . '\z#u', $eventName);
    }

    /**
     * Fire a WordPress action hook for the event.
     *
     * @param array<mixed> $payload
     */
    protected function fireWordPressAction(string $event, array $payload): void
    {
        // Off unless the plugin sets `events.wordpress_actions`: an event named like a core hook (`init`) must never fire it.
        if (!function_exists('do_action') || !$this->container->bound('config') || $this->container->make('config')->get('events.wordpress_actions', false) !== true) {
            return;
        }

        if (!$this->container instanceof Application) {
            throw new \LogicException('WordPress event bridging requires a plugin Application.');
        }

        $prefix = str_replace('-', '_', $this->container->pluginSlug());
        $hook = $prefix . '_' . $this->eventToWordPressHook($event);

        do_action($hook, ...array_values($payload)); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook is prefixed with the owning application's validated plugin slug above.
    }

    /**
     * Convert an event name to a WordPress hook name.
     */
    protected function eventToWordPressHook(string $event): string
    {
        // Convert namespace to hook format
        // App\Events\UserRegistered -> app_events_user_registered
        $hook = str_replace('\\', '_', $event);
        $hook = preg_replace('/([A-Z])/', '_$1', $hook);
        $hook = strtolower(trim($hook, '_'));
        $hook = str_replace('__', '_', $hook);

        return $hook;
    }

    /**
     * {@inheritDoc}
     */
    public function hasListeners(string $eventName): bool
    {
        return isset($this->listeners[$eventName])
            || !empty($this->getWildcardListeners($eventName));
    }

    /**
     * {@inheritDoc}
     */
    public function forget(string $event): void
    {
        if (str_contains($event, '*')) {
            unset($this->wildcards[$event]);
        } else {
            unset($this->listeners[$event]);
        }
    }

    /**
     * Remove all of the listeners from the dispatcher.
     */
    public function flush(): void
    {
        $this->listeners = [];
        $this->wildcards = [];
        $this->subscribers = [];
        $this->queueResolver = null;
    }

    /**
     * Register the queue resolver implementation.
     */
    public function setQueueResolver(Closure $resolver): static
    {
        $this->queueResolver = $resolver;

        return $this;
    }
}
