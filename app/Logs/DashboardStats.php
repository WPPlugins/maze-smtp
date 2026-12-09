<?php
/**
 * Numbers for the dashboard.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Logs;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\ConnectionInterface;
use MazeSmtp\Models\Message;

/**
 * Aggregates over message rows for a window of days. Days are the site's local days.
 *
 * @since 0.1.0
 */
class DashboardStats
{
    public function __construct(protected ConnectionInterface $db)
    {
    }

    /**
     * The stretches between `$from` and `$until` (Unix times) in which the zone's UTC offset does not change. The last
     * stretch has no end (`to` is `null`).
     *
     * @since 1.5.0
     * @return list<array{from: int, to: int|null, offset: int}>
     */
    public static function offsetSegments(\DateTimeZone $zone, int $from, int $until): array
    {
        $transitions = $zone->getTransitions($from, $until);
        if ($transitions === [] || $transitions === false) {
            return [['from' => $from, 'to' => null, 'offset' => $zone->getOffset(new \DateTimeImmutable('@' . $from))]];
        }

        $segments = [];
        foreach ($transitions as $index => $transition) {
            $segments[] = [
                'from'   => max($from, (int) $transition['ts']),
                'to'     => isset($transitions[$index + 1]) ? (int) $transitions[$index + 1]['ts'] : null,
                'offset' => (int) $transition['offset'],
            ];
        }

        return $segments;
    }

    /**
     * @since 0.1.0
     * @return array<string, mixed>
     */
    public function summary(int $days): array
    {
        $days   = in_array($days, [7, 14, 30, 90], true) ? $days : 7;
        $today  = new \DateTimeImmutable('today', wp_timezone());
        $from   = $today->modify('-' . ($days - 1) . ' days');
        $since  = gmdate('Y-m-d H:i:s', $from->getTimestamp());

        $messages = (new Message())->getTable();
        $totals = array_fill_keys(Message::STATUSES, 0);
        foreach ($this->db->select("SELECT status, COUNT(*) AS total FROM {$messages} WHERE created_at >= %s GROUP BY status", [$since]) as $row) {
            $totals[(string) $row['status']] = (int) $row['total'];
        }

        $series = [];
        for ($day = $from; $day <= $today; $day = $day->modify('+1 day')) {
            $series[$day->format('Y-m-d')] = ['date' => $day->format('Y-m-d'), 'delivered' => 0, 'failed' => 0, 'retrying' => 0, 'simulated' => 0];
        }
        // Each stretch of time with one UTC offset is grouped with that offset, so a message is filed under the local day it
        // was created on, even when the window spans a daylight-saving change.
        foreach (self::offsetSegments(wp_timezone(), $from->getTimestamp(), time()) as $segment) {
            $sql  = "SELECT DATE(DATE_ADD(created_at, INTERVAL %d SECOND)) AS day, status, COUNT(*) AS total
             FROM {$messages} WHERE created_at >= %s";
            $args = [$segment['offset'], gmdate('Y-m-d H:i:s', $segment['from'])];
            if ($segment['to'] !== null) {
                $sql   .= ' AND created_at < %s';
                $args[] = gmdate('Y-m-d H:i:s', $segment['to']);
            }
            $sql .= ' GROUP BY day, status';

            foreach ($this->db->select($sql, $args) as $row) {
                $key = (string) $row['day'];
                if (!isset($series[$key])) {
                    continue;
                }
                $bucket = match ((string) $row['status']) {
                    Message::DELIVERED => 'delivered',
                    Message::FAILED    => 'failed',
                    Message::SIMULATED => 'simulated',
                    default            => 'retrying',
                };
                $series[$key][$bucket] += (int) $row['total'];
            }
        }

        $recovered = (int) $this->db->selectVar(
            "SELECT COUNT(*) FROM {$messages} WHERE created_at >= %s AND status = %s AND attempt_count > 1",
            [$since, Message::DELIVERED]
        );

        $sent     = $totals[Message::DELIVERED];
        $failed   = $totals[Message::FAILED];
        $finished = $sent + $failed;

        return [
            'days'            => $days,
            'from'            => $from->format('Y-m-d'),
            'to'              => $today->format('Y-m-d'),
            'totals'          => [
                'all'         => array_sum($totals),
                'delivered'   => $sent,
                'failed'      => $failed,
                'in_progress' => $totals[Message::PENDING] + $totals[Message::SENDING] + $totals[Message::RETRY_SCHEDULED],
                'simulated'   => $totals[Message::SIMULATED],
                'recovered'   => $recovered,
            ],
            'delivery_rate'   => $finished > 0 ? round($sent / $finished * 100, 1) : null,
            'series'          => array_values($series),
        ];
    }
}
