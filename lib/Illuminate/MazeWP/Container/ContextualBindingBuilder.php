<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Container;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Contracts\Container\ContextualBindingBuilder as ContextualBindingBuilderContract;

// Laravel 13.x: Illuminate\Container\ContextualBindingBuilder
/**
 * The `when(A)->needs(B)->give(C)` chain: class A receives C wherever it asks for B.
 *
 * @example
 * $container->when(PhotoController::class)
 *     ->needs(FileSystem::class)
 *     ->give(LocalFileSystem::class);
 */
class ContextualBindingBuilder implements ContextualBindingBuilderContract
{
    /**
     * The underlying container instance.
     */
    protected Container $container;

    /**
     * The concrete instances we're building for.
     *
     * @var array<string>
     */
    protected array $concrete;

    /**
     * The abstract target needed by the context.
     */
    protected string $needs;

    /**
     * Create a new contextual binding builder.
     *
     * @param Container $container
     * @param array<string> $concrete
     */
    public function __construct(Container $container, array $concrete)
    {
        $this->container = $container;
        $this->concrete = $concrete;
    }

    /**
     * {@inheritDoc}
     */
    public function needs(string $abstract): static
    {
        $this->needs = $abstract;

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function give(mixed $implementation): void
    {
        foreach ($this->concrete as $concrete) {
            $this->container->addContextualBinding($concrete, $this->needs, $implementation);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function giveTagged(string $tag): void
    {
        $this->give(function (Container $container) use ($tag) {
            return $container->tagged($tag);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function giveConfig(string $key, mixed $default = null): void
    {
        $this->give(function (Container $container) use ($key, $default) {
            $config = $container->make('config');
            return $config->get($key, $default);
        });
    }
}
