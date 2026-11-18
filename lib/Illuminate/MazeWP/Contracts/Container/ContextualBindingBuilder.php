<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Contracts\Container;

defined('ABSPATH') || exit;

// Laravel 13.x: Illuminate\Contracts\Container\ContextualBindingBuilder
/**
 * The contract of the `when()->needs()->give()` chain.
 */
interface ContextualBindingBuilder
{
    /**
     * Define the abstract target that depends on the context.
     *
     * @param string $abstract The abstract type needed by the context
     * @return static
     */
    public function needs(string $abstract): static;

    /**
     * Define the implementation for the contextual binding.
     *
     * For a class dependency: a class name (built by the container), a closure receiving the container, or a
     * ready object. For a `$parameter`: the value itself, or a closure receiving the container.
     *
     * @param mixed $implementation The concrete implementation
     */
    public function give(mixed $implementation): void;

    /**
     * Define tagged implementations for the contextual binding.
     *
     * @param string $tag The tag name
     */
    public function giveTagged(string $tag): void;

    /**
     * Specify the configuration item to bind as a primitive.
     *
     * @param string $key The configuration key
     * @param mixed $default Default value if config not found
     */
    public function giveConfig(string $key, mixed $default = null): void;
}
