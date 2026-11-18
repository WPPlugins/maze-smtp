<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Exceptions;

defined('ABSPATH') || exit;

use Exception;

// Maze-native: common root of the framework exceptions
/**
 * Base exception for the Illuminate Maze framework.
 *
 * All framework exceptions extend from this base class,
 * allowing for granular or broad exception handling.
 */
class MazeException extends Exception
{
    /**
     * Create a new exception instance.
     */
    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Report the exception through the application's error handler, which writes it to the `core`
     * log channel when a site has switched that on. Override in subclasses for custom reporting.
     *
     * @since 0.2.0 Reports through the error handler instead of writing to PHP's error log.
     */
    public function report(): void
    {
        if (!\Illuminate\MazeSmtp\Foundation\Application::hasInstance()) {
            return;
        }

        $container = \Illuminate\MazeSmtp\Foundation\Application::getInstance();
        if ($container->has(\Illuminate\MazeSmtp\Foundation\Exceptions\Handler::class)) {
            $container->make(\Illuminate\MazeSmtp\Foundation\Exceptions\Handler::class)->report($this);
        }
    }
}
