<?php
/**
 * A message-state write that a send depends on was refused.
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

/**
 * Raised when a row write that must succeed before, or record, a provider call is refused or fails. The delivery service
 * never treats such a write as saved: before a provider call the message is not sent, and after acceptance it is recorded
 * as outcome unknown, so it is not sent again.
 *
 * @since 1.5.0
 */
final class LogWriteException extends \RuntimeException
{
}
