<?php
/**
 * Store configured mail connections as a small Maze settings entity.
 *
 * @package MazeSmtp
 * @since   1.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Repositories;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Cache\DatabaseLock;
use Illuminate\MazeSmtp\WordPress\Settings\SettingsRepository;
use MazeSmtp\Models\Connection;

/**
 * Reads and writes the bounded connection list in `illuminate_maze_options`.
 *
 * @since 1.1.0
 */
final class ConnectionRepository
{
    private const ENTITY_KEY = 'connections';

    /** The plugin slug the settings store keys its rows by. */
    private const PLUGIN = 'maze-smtp';

    private DatabaseLock $lock;

    public function __construct(
        protected SettingsRepository $store,
        DatabaseLock $lock,
    ) {
        $this->lock = $lock;
    }

    /**
     * Every configured connection, oldest first.
     *
     * @return list<Connection>
     */
    public function all(): array
    {
        return array_map(static fn (array $record): Connection => Connection::fromRecord($record), $this->records());
    }

    public function find(int $id): ?Connection
    {
        foreach ($this->records() as $record) {
            if ((int) $record['id'] === $id) {
                return Connection::fromRecord($record);
            }
        }

        return null;
    }

    /**
     * Create a connection and assign a stable numeric id.
     *
     * @param array<string, mixed> $attributes
     */
    public function create(array $attributes): Connection
    {
        return $this->withWriteLock(function () use ($attributes): Connection {
            $records = $this->records();
            $this->assertUniqueSender($records, (string) ($attributes['from_email'] ?? ''));

            $ids = array_map(static fn (array $record): int => (int) $record['id'], $records);
            $ids[] = (int) $this->store->getFrom(self::PLUGIN, 'last_connection_id', 0);
            $lastId = max($ids);
            $id = $lastId + 1;
            if (!$this->store->set('last_connection_id', $id, 'no')) {
                throw new \RuntimeException('Could not allocate a MazeSMTP connection id.');
            }

            $now = gmdate('Y-m-d H:i:s');
            $connection = Connection::fromRecord(array_merge($attributes, [
                'id' => $id,
                'created_at' => $now,
                'updated_at' => $now,
            ]));
            $records[] = $connection->toRecord();
            $this->save($records);

            return $connection;
        });
    }

    /**
     * Update a connection while preserving its id and creation time.
     *
     * @param array<string, mixed> $attributes
     */
    public function update(int $id, array $attributes): ?Connection
    {
        return $this->withWriteLock(function () use ($id, $attributes): ?Connection {
            $records = $this->records();
            foreach ($records as $index => $record) {
                if ((int) $record['id'] !== $id) {
                    continue;
                }

                $this->assertUniqueSender($records, (string) ($attributes['from_email'] ?? $record['from_email']), $id);
                $updated = Connection::fromRecord(array_merge($record, $attributes, [
                    'id' => $id,
                    'created_at' => $record['created_at'] ?? null,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ]));
                $records[$index] = $updated->toRecord();
                $this->save($records);

                return $updated;
            }

            return null;
        });
    }

    /**
     * Change only one connection's settings, as a read-modify-write under the write lock. A refresh or a pause made by
     * another request is therefore never overwritten by a stale copy. `$change` receives the current settings and
     * returns the new ones; `updated_at` is left as it is, because the settings are internal state.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     */
    public function patchSettings(int $id, callable $change): ?Connection
    {
        return $this->withWriteLock(function () use ($id, $change): ?Connection {
            $records = $this->records();
            foreach ($records as $index => $record) {
                if ((int) $record['id'] !== $id) {
                    continue;
                }

                $settings = is_array($record['settings'] ?? null) ? $record['settings'] : [];
                $record['settings'] = $change($settings);
                $updated = Connection::fromRecord($record);
                $records[$index] = $updated->toRecord();
                $this->save($records);

                return $updated;
            }

            return null;
        });
    }

    /**
     * Run the work while no other request refreshes this connection's sign-in. Answers `[false, null]` when another
     * request holds the lock, so the caller waits and reads the connection again.
     *
     * @since 1.3.0
     * @template T
     * @param callable(): T $work
     * @return array{0: bool, 1: T|null}
     */
    public function attemptRefresh(int $id, callable $work): array
    {
        return $this->lock->attempt('refresh-' . $id, $work);
    }

    public function delete(int $id): bool
    {
        return $this->withWriteLock(function () use ($id): bool {
            $records = $this->records();
            foreach ($records as $index => $record) {
                if ((int) $record['id'] === $id) {
                    unset($records[$index]);
                    $this->save(array_values($records));

                    return true;
                }
            }

            return false;
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function records(): array
    {
        // A fresh read. The store's request cache keeps the value it first read, and a write lock only orders writers: a
        // copy read before another request's write would otherwise be written back over that write.
        $stored = $this->store->getFrom(self::PLUGIN, self::ENTITY_KEY, []);
        if (!is_array($stored)) {
            return [];
        }

        $records = [];
        foreach ($stored as $record) {
            if (is_array($record) && (int) ($record['id'] ?? 0) > 0) {
                $records[] = $record;
            }
        }

        usort($records, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);

        return $records;
    }

    /**
     * @param list<array<string, mixed>> $records
     */
    private function save(array $records): void
    {
        if (!$this->store->setEntity(self::ENTITY_KEY, array_values($records))) {
            throw new \RuntimeException('Could not save MazeSMTP connections.');
        }
    }

    /**
     * @param list<array<string, mixed>> $records
     */
    private function assertUniqueSender(array $records, string $email, ?int $ignoreId = null): void
    {
        foreach ($records as $record) {
            if ((int) $record['id'] !== $ignoreId && strcasecmp((string) $record['from_email'], $email) === 0) {
                throw new \DomainException('A MazeSMTP connection already uses this sender address.');
            }
        }
    }

    /**
     * Serialize collection changes so two admin requests cannot overwrite each other's updates.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function withWriteLock(callable $work): mixed
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            [$locked, $result] = $this->lock->attempt('connections-write', fn (): array => [$work()]);
            if ($locked && is_array($result) && array_key_exists(0, $result)) {
                return $result[0];
            }

            usleep(25_000);
        }

        throw new \RuntimeException('Another MazeSMTP connection change is still in progress. Please try again.');
    }
}
