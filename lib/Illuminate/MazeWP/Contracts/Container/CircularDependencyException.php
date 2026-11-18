<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Contracts\Container;

defined('ABSPATH') || exit;

use Exception;

// Laravel 13.x: Illuminate\Contracts\Container\CircularDependencyException
/**
 * Exception thrown when building a class needs that same class further down its dependency chain.
 *
 * It is not a {@see BindingResolutionException}, so an optional or nullable parameter never hides it.
 *
 * @since 0.2.0
 */
class CircularDependencyException extends Exception
{
}
