<?php
/**
 * Runs the deferred retries.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\ConnectionInterface;
use Illuminate\MazeSmtp\Log\Logger;
use MazeSmtp\Models\Message;
use MazeSmtp\Support\Settings;

/**
 * Picks up messages whose retry is due. The message row is the source of truth: a message is claimed with one
 * conditional UPDATE, so two overlapping runs never send it twice. Work a request abandoned mid-send is put back in
 * line once the lease has passed: a first send (`pending`) that never reached its dispatch mark. A message whose request
 * died after the mark was saved may have reached its provider: it is marked failed (outcome unknown) and is never sent
 * again, unless its provider key can be replayed under that same key.
 *
 * While simulation mode is on, waiting retries stay where they are: a staging copy of a live site sends nothing.
 *
 * Runs every minute from the plugin's scheduler (WP-Cron); WP-Cron is traffic-driven, so a retry can run later
 * than its due time but never earlier.
 *
 * @since 0.1.0
 */
class RetryWorker
{
    /** Messages per run. */
    public const BATCH = 20;

    /** Seconds after which a claim is considered abandoned. */
    public const LEASE = 600;

    /** Seconds a run may spend sending before it leaves the rest to the next run. */
    public const BUDGET = 30;

    public function __construct(
        protected DeliveryService $delivery,
        protected ConnectionInterface $db,
        protected Settings $settings,
        protected Logger $logger,
    ) {
    }

    /**
     * @since 0.1.0
     * @return int Messages retried.
     */
    public function run(): int
    {
        if ($this->settings->bool('simulate')) {
            return 0;
        }

        $this->recoverAbandoned();

        $started = time();
        $count   = 0;
        $due     = Message::query()
            ->where('status', Message::RETRY_SCHEDULED)
            ->where('next_attempt_at', '<=', gmdate('Y-m-d H:i:s'))
            ->orderBy('next_attempt_at')
            ->limit(self::BATCH)
            ->get();

        foreach ($due as $message) {
            if (time() - $started > self::BUDGET) {
                break;
            }

            if (!$this->claim($message)) {
                continue;
            }

            // Reload the claimed row: the model must know it is `sending`, or writing `retry_scheduled` back after
            // another failure looks like no change and is skipped, leaving the message stuck.
            $message->refresh();
            $count++;

            try {
                $this->delivery->retry($message);
            } catch (\Throwable $e) {
                // One message must not stop the batch; its claim is recovered after the lease.
                if ($this->logger->isEnabled()) {
                    $this->logger->error('Retry of message ' . $message->id . ' failed: ' . $e->getMessage(), ['exception' => $e]);
                }
            }
        }

        return $count;
    }

    /**
     * @since 0.1.0
     */
    public function claim(Message $message): bool
    {
        $affected = $this->db->statement(
            'UPDATE ' . $this->table() . ' SET status = %s, claimed_at = %s WHERE id = %d AND status = %s',
            [Message::SENDING, gmdate('Y-m-d H:i:s'), $message->id, Message::RETRY_SCHEDULED]
        );

        return $affected === 1;
    }

    /**
     * Put abandoned work back in line, due now: claims older than the lease, and first sends still `pending` after it
     * (the request that captured them died). A `pending` message without its payload cannot be replayed and is left
     * for the log.
     *
     * @since 0.1.0
     */
    public function recoverAbandoned(): void
    {
        $now    = gmdate('Y-m-d H:i:s');
        $before = gmdate('Y-m-d H:i:s', time() - self::LEASE);

        // A first send with no dispatch mark never reached its provider: it is due again.
        $this->db->statement(
            'UPDATE ' . $this->table() . ' SET status = %s, next_attempt_at = %s WHERE status = %s AND claimed_at IS NULL AND created_at < %s AND payload IS NOT NULL',
            [Message::RETRY_SCHEDULED, $now, Message::PENDING, $before]
        );

        // Anything marked for sending and not finished may have reached its provider. The delivery service decides: a
        // replayable provider key goes back in line, anything else is marked failed and is never sent again.
        $stale = Message::query()
            ->whereIn('status', [Message::SENDING, Message::PENDING])
            ->whereNotNull('claimed_at')
            ->where('claimed_at', '<', $before)
            ->orderBy('claimed_at')
            ->limit(self::BATCH)
            ->get();

        foreach ($stale as $message) {
            try {
                $this->delivery->abandoned($message);
            } catch (\Throwable $e) {
                if ($this->logger->isEnabled()) {
                    $this->logger->error('Recovery of message ' . $message->id . ' failed: ' . $e->getMessage(), ['exception' => $e]);
                }
            }
        }
    }

    protected function table(): string
    {
        return (new Message())->getTable();
    }
}
