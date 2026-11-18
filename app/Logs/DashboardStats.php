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
     * @since 0.1.0
     * @return array<string, mixed>
     */
    public function summary(int $days): array
    {
        $days   = in_array($days, [7, 14, 30, 90], true) ? $days : 7;
        $offset = (int) wp_timezone()->getOffset(new \DateTimeImmutable('now'));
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
        $rows = $this->db->select(
            "SELECT DATE(DATE_ADD(created_at, INTERVAL %d SECOND)) AS day, status, COUNT(*) AS total
             FROM {$messages} WHERE created_at >= %s GROUP BY day, status",
            [$offset, $since]
        );
        foreach ($rows as $row) {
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
