<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Contracts\Container;

defined('ABSPATH') || exit;

use Exception;

// Laravel 13.x: Illuminate\Contracts\Container\BindingResolutionException
/**
 * Exception thrown when a binding cannot be resolved.
 */
class BindingResolutionException extends Exception
{
}
