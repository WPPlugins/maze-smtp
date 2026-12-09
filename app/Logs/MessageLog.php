<?php
/**
 * Reading and deleting the log.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Logs;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\Eloquent\Builder;
use MazeSmtp\Models\Message;
use MazeSmtp\Support\Settings;

/**
     * Queries over messages, deletion and retention.
 *
 * Messages that are being sent right now (`pending`, `sending`) are never deleted, so a delete cannot pull a row out
 * from under the lifecycle.
 *
 * @since 0.1.0
 */
class MessageLog
{
    /** Message columns needed by the detail response; the retry payload stays out of ordinary log reads. */
    protected const DETAIL_COLUMNS = [
        'id', 'status', 'connection_id', 'subject', 'from_email', 'from_name', 'to_list', 'recipients', 'content_type',
        'headers', 'body', 'alt_body', 'attachments', 'source', 'attempt_count', 'retry_count', 'attempt_log',
        'next_attempt_at', 'error_class', 'last_error', 'provider_message_id', 'sent_at', 'created_at',
    ];

    /** @var list<string> */
    public const IN_FLIGHT = [Message::PENDING, Message::SENDING];

    /** Rows removed per statement. */
    public const CHUNK = 500;

    /** The date filter's choices, in seconds back from now. */
    public const PERIODS = ['24h' => DAY_IN_SECONDS, '7d' => 7 * DAY_IN_SECONDS, '30d' => 30 * DAY_IN_SECONDS, '90d' => 90 * DAY_IN_SECONDS];

    public function __construct(protected Settings $settings)
    {
    }

    /**
     * A filtered query, newest first.
     *
     * @since 0.1.0
     * @param array{status?: string, search?: string, connection_id?: int, period?: string} $filters
     * @return Builder<Message>
     */
    public function query(array $filters = []): Builder
    {
        $query = Message::query();

        $status = (string) ($filters['status'] ?? '');
        if ($status === 'in_progress') {
            $query->whereIn('status', [Message::PENDING, Message::SENDING, Message::RETRY_SCHEDULED]);
        } elseif (in_array($status, Message::STATUSES, true)) {
            $query->where('status', $status);
        }

        if (!empty($filters['connection_id'])) {
            $query->where('connection_id', (int) $filters['connection_id']);
        }

        $period = (string) ($filters['period'] ?? '');
        if (isset(self::PERIODS[$period])) {
            $query->where('created_at', '>=', gmdate('Y-m-d H:i:s', time() - self::PERIODS[$period]));
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(static function (Builder $q) use ($search): void {
                $q->whereLike('subject', $search)
                    ->orWhereLike('to_list', $search)
                    ->orWhereLike('from_email', $search);
            });
        }

        return $query->orderBy('id', 'desc');
    }

    /**
     * One page of the log by keyset: the messages older than `$before` (an id), newest first, so a page costs the
     * same however deep it is.
     *
     * @since 0.1.0
     * @param array{status?: string, search?: string, connection_id?: int, period?: string} $filters
     * @return array{items: list<Message>, next: int|null, total: int}
     */
    public function page(array $filters, int $before, int $perPage, int $page = 0): array
    {
        $query = $this->query($filters)->select(
            'id', 'status', 'subject', 'to_list', 'from_email', 'connection_id', 'source', 'attempt_count', 'retry_count',
            'error_class', 'last_error', 'next_attempt_at', 'created_at', 'sent_at'
        );

        if ($before === 0 && $page > 1) {
            // A jump to a page number reads it in one query, from its offset. The row just before the page is read as well,
            // so the page can be left in the usual way; it is not part of the page.
            $offset = ($page - 1) * $perPage;
            $window = array_values($query->offset($offset - 1)->limit($perPage + 2)->get()->all());
            $rows   = array_slice($window, 1, $perPage + 1);
        } else {
            if ($before > 0) {
                $query->where('id', '<', $before);
            }
            $rows = array_values($query->limit($perPage + 1)->get()->all());
        }

        $hasMore = count($rows) > $perPage;
        $rows    = array_slice($rows, 0, $perPage);

        return [
            'items' => $rows,
            'next'  => $hasMore && $rows !== [] ? end($rows)->id : null,
            'total' => $this->query($filters)->count(),
        ];
    }

    /** Load one log detail without fetching its replay payload. */
    public function findDetail(int $id): ?Message
    {
        $message = Message::query()->select(...self::DETAIL_COLUMNS)->where('id', $id)->first();

        return $message instanceof Message ? $message : null;
    }

    /** Load the newest matching detail after an id, used by the test email response. */
    public function latestDetailAfter(int $id, string $source): ?Message
    {
        $message = Message::query()->select(...self::DETAIL_COLUMNS)
            ->where('id', '>', $id)
            ->where('source', $source)
            ->orderBy('id', 'desc')
            ->first();

        return $message instanceof Message ? $message : null;
    }

    /**
     * Delete messages by id; in-flight ones are skipped.
     *
     * @since 0.1.0
     * @param list<int> $ids
     * @return array{deleted: int, skipped: int}
     */
    public function delete(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return ['deleted' => 0, 'skipped' => 0];
        }

        $deleted = 0;
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows      = Message::query()->select('id', 'status')->whereIn('id', $chunk)->get()->all();
            $deletable = array_values(array_map(
                static fn (Message $m): int => $m->id,
                array_filter($rows, static fn (Message $m): bool => !in_array($m->status, self::IN_FLIGHT, true))
            ));

            $deleted += $this->deleteIds($deletable);
        }

        return ['deleted' => $deleted, 'skipped' => count($ids) - $deleted];
    }

    /**
     * Delete every message matching the filters (all of them with no filter), in batches.
     *
     * @since 0.1.0
     * @param array{status?: string, search?: string, connection_id?: int, period?: string} $filters
     * @return array{deleted: int, skipped: int}
     */
    public function deleteMatching(array $filters = []): array
    {
        $deleted = 0;
        $skipped = 0;
        $afterId = PHP_INT_MAX;

        do {
            $rows = $this->query($filters)->select('id', 'status')->where('id', '<', $afterId)->limit(self::CHUNK)->get()->all();
            if ($rows === []) {
                break;
            }

            $afterId   = min(array_map(static fn (Message $m): int => $m->id, $rows));
            $deletable = [];
            foreach ($rows as $row) {
                if (in_array($row->status, self::IN_FLIGHT, true)) {
                    $skipped++;
                } else {
                    $deletable[] = $row->id;
                }
            }

            $deleted += $this->deleteIds($deletable);
        } while (count($rows) === self::CHUNK);

        return ['deleted' => $deleted, 'skipped' => $skipped];
    }

    /**
     * Retention: delete final messages older than the configured number of days.
     *
     * @since 0.1.0
     * @return int Messages deleted.
     */
    public function prune(): int
    {
        $days = $this->settings->int('retention_days');
        if ($days <= 0) {
            return 0;
        }

        $cutoff  = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
        $deleted = 0;

        do {
            $ids = array_values(array_map(
                static fn (Message $m): int => $m->id,
                Message::query()->select('id')->whereIn('status', Message::FINAL_STATUSES)->where('created_at', '<', $cutoff)
                    ->orderBy('id')->limit(self::CHUNK)->get()->all()
            ));
            $deleted += $this->deleteIds($ids);
        } while (count($ids) === self::CHUNK);

        return $deleted;
    }

    /**
     * @param list<int> $ids
     */
    protected function deleteIds(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        // The in-flight condition is part of the DELETE itself: a row the worker claims after it was read is kept.
        $query = Message::query()->whereIn('id', $ids);
        foreach (self::IN_FLIGHT as $status) {
            $query->where('status', '!=', $status);
        }

        return $query->delete();
    }
}
