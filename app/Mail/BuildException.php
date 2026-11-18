<?php
/**
 * A message that cannot be built.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

/**
 * Raised before any transport runs, with the failure class to record.
 *
 * @since 0.1.0
 */
class BuildException extends \RuntimeException
{
    public function __construct(public readonly FailureClass $failure, string $message, public readonly string $failureCode = '')
    {
        parent::__construct($message);
    }
}
