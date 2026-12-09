<?php
/**
 * A connection type that can check its account on demand.
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Transports;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Models\Connection;

/**
 * A transport whose provider can say, without sending mail, whether the saved keys work and the account is set up to
 * send. The connection screen offers the check as a button; it runs only when the admin presses it.
 *
 * @since 1.5.0
 */
interface ConnectionCheck
{
    /**
     * Ask the provider about the saved connection. Sends no mail.
     *
     * @since 1.5.0
     * @return array{ok: bool, message: string, failure: ?FailureClass}
     */
    public function check(Connection $connection): array;
}
