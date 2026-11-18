<?php
/**
 * The routing contract.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Routing;

defined('ABSPATH') || exit;

use MazeSmtp\Models\Connection;

/**
 * Decides which connection each attempt of a message uses. The delivery lifecycle asks it three questions and
 * owns everything else (attempt limits, timing, classes, logging), so a router can never send a message twice or
 * more than 1 + 3 times.
 *
 * MazeSMTP binds {@see DefaultRouter}. An add-on with other rules (rules by recipient or source, several
 * connections per sender, weighted balancing) binds its own implementation in the container, usually by
 * extending `DefaultRouter`:
 *
 * ```php
 * maze_smtp()->app()->singleton(\MazeSmtp\Mail\Routing\Router::class, MyRouter::class);
 * ```
 *
 * Every method returns an **available** connection (enabled and complete); the lifecycle checks it again before
 * sending and records a configuration failure when it is not. A test email that names a connection skips the
 * router entirely.
 *
 * `$tried` lists the connection ids of the message's attempts so far, oldest first; `0` stands for PHP mail with
 * WordPress's defaults (no connection).
 *
 * @since 0.1.0
 */
interface Router
{
    /**
     * The connection for the first attempt.
     *
     * @since 0.1.0
     * @param string               $from The From address after WordPress's `wp_mail_from` filter.
     * @param array<string, mixed> $atts The `wp_mail()` arguments: to, subject, message, headers, attachments.
     */
    public function first(string $from, array $atts): Connection;

    /**
     * The connection tried at once, in the same request, after the first attempt failed for a temporary reason;
     * `null` for none.
     *
     * @since 0.1.0
     * @param list<int> $tried
     */
    public function fallback(array $tried): ?Connection;

    /**
     * The connection for a deferred retry.
     *
     * @since 0.1.0
     * @param list<int> $tried Never empty.
     */
    public function retry(array $tried): Connection;
}
