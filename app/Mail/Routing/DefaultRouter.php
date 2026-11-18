<?php
/**
 * MazeSMTP's routing rules.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Routing;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\Connections;
use MazeSmtp\Models\Connection;

/**
 * Routing by sender, with one default and one fallback (OD-22, OD-23).
 *
 * - **First attempt:** the available connection whose sender is the message's From → the default connection → the
 *   first available connection → PHP mail with WordPress's defaults when none is set up. The
 *   `maze_smtp_connection` filter may then pick another available connection.
 * - **Fallback:** the configured fallback, when it is available and was not tried yet.
 * - **Retry:** the first of (the original connection, the fallback) that is available and not tried yet; once both
 *   were tried, the original again (a temporary failure may have cleared); when neither is available, whatever
 *   sends first attempts now.
 *
 * @since 0.1.0
 */
class DefaultRouter implements Router
{
    public function __construct(protected Connections $connections)
    {
    }

    public function first(string $from, array $atts): Connection
    {
        $resolved = $this->connections->bySender($from) ?? $this->connections->primary();

        /**
         * Filters the connection a message is sent through first. Return the id of another connection to route
         * the message there; a turned-off, incomplete or unknown id is ignored. The fallback and the retries
         * follow the usual rules.
         *
         * @since 0.1.0
         *
         * @param int                  $connection_id The chosen connection; 0 is PHP mail with WordPress's defaults.
         * @param array<string, mixed> $atts          The `wp_mail()` arguments: to, subject, message, headers, attachments.
         * @param string               $from          The From address after WordPress's `wp_mail_from` filter.
         */
        $filtered = (int) apply_filters('maze_smtp_connection', (int) $resolved->id, $atts, $from);

        if ($filtered !== (int) $resolved->id && ($chosen = $this->connections->find($filtered)) !== null && $this->connections->isAvailable($chosen)) {
            return $chosen;
        }

        return $resolved;
    }

    public function fallback(array $tried): ?Connection
    {
        $fallback = $this->connections->fallback();

        return $fallback !== null && !in_array($fallback->id, $tried, true) ? $fallback : null;
    }

    public function retry(array $tried): Connection
    {
        $original   = $this->connections->find($tried[0] ?? 0);
        $candidates = array_values(array_filter(
            [$original, $this->connections->fallback()],
            fn (?Connection $c): bool => $c !== null && $this->connections->isAvailable($c)
        ));

        foreach ($candidates as $candidate) {
            if (!in_array($candidate->id, $tried, true)) {
                return $candidate;
            }
        }

        return $candidates[0] ?? $this->connections->primary();
    }
}
