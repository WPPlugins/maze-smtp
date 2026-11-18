<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Auth\Access;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\WordPress\Exceptions\MazeException;

// Laravel 13.x: Illuminate\Auth\Access\AuthorizationException
/**
 * The current user may not do what was asked; rendered as 403.
 */
class AuthorizationException extends MazeException
{
    /**
     * Create a new authorization exception.
     */
    public function __construct(string $message = 'This action is unauthorized.', int $code = 403)
    {
        parent::__construct($message, $code);
    }
}
