<?php
/**
 * The alert sent when a connection's sign-in is lost.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Alerts;

defined('ABSPATH') || exit;

use MazeSmtp\Models\Connection;

/**
 * The only alert MazeSMTP Free sends (ADR 009). The OAuth lifecycle depends on this contract; the channel that
 * delivers it is bound in {@see \MazeSmtp\Providers\OAuthServiceProvider}.
 *
 * @since 1.2.0
 */
interface SignInAlert
{
    /**
     * Tell the owner that a connection was paused because its sign-in is lost. Returns `false` when the alert could not
     * be sent; the caller does not retry it.
     *
     * @since 1.2.0
     */
    public function signInLost(Connection $connection, string $reason): bool;
}
