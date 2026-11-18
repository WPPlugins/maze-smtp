<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Database\Concerns;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\ConnectionInterface;
use Illuminate\MazeSmtp\Database\MySqlConnection;
use Illuminate\MazeSmtp\Database\LostConnectionException;
use Illuminate\MazeSmtp\Database\QueryException;

// Laravel 13.x: Illuminate\Database\Concerns\ManagesTransactions
/**
 * Transaction units, nested savepoints and work after the outermost commit.
 *
 * Differs from Laravel: namespaced plugin copies share a versioned, data-only record for the same wpdb
 * connection. This coordinates cooperating Maze copies, not arbitrary SQL from other plugins. MySQL's
 * guard detects interference; it cannot undo changes somebody else already committed.
 */
class ManagesTransactions
{
    /** @var array{depth: int, after: list<array{int, callable(): void}>, lost: ?string, guard: ?string, connection: ?int} */
    protected array $local = ['depth' => 0, 'after' => [], 'lost' => null, 'guard' => null, 'connection' => null];

    public function __construct(protected ConnectionInterface $driver)
    {
    }

    /**
     * @return array{depth: int, after: list<array{int, callable(): void}>, lost: ?string, guard: ?string, connection: ?int}
     */
    protected function &state(): array
    {
        if ($this->driver instanceof MySqlConnection) {
            $key = $this->driver->transactionIdentity();
            if (isset($GLOBALS['illuminate_maze_transactions_v1'][$key])) {
                return $GLOBALS['illuminate_maze_transactions_v1'][$key];
            }
        }
        return $this->local;
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function run(callable $work): mixed
    {
        if ($this->driver instanceof MySqlConnection) {
            $GLOBALS['illuminate_maze_transactions_v1'][$this->driver->transactionIdentity()] ??= $this->local;
        }
        $state =& $this->state();
        $level = $state['depth'];
        if ($state['lost'] !== null) {
            throw new LostConnectionException($state['lost']); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }
        if ($level === 0) {
            try {
                $this->driver->beginTransaction();
            } catch (\Throwable $e) {
                if ($this->driver instanceof MySqlConnection) {
                    unset($GLOBALS['illuminate_maze_transactions_v1'][$this->driver->transactionIdentity()]);
                }
                throw $e;
            }
        } else {
            $this->savepoint('SAVEPOINT', $level);
        }
        $state['depth']++;
        try {
            try {
                $result = $work();
                $this->assertHealthy();
                if ($level > 0) {
                    $this->savepoint('RELEASE SAVEPOINT', $level);
                } else {
                    $this->driver->commit();
                    if ($this->driver->lastError() !== '') {
                        throw new QueryException('The database did not save the changes: ' . $this->driver->lastError());
                    }
                }
            } catch (\Throwable $e) {
                $state['after'] = array_values(array_filter($state['after'], static fn (array $item): bool => $item[0] <= $level));
                try {
                    if ($level === 0) {
                        $this->driver->rollBack();
                    } elseif ($state['lost'] === null) {
                        $this->savepoint('ROLLBACK TO SAVEPOINT', $level);
                        $this->savepoint('RELEASE SAVEPOINT', $level);
                    }
                } catch (\Throwable $rollback) {
                    $this->markLost('The transaction boundary was lost; rollback cannot be guaranteed: ' . $rollback->getMessage());
                }
                if ($e instanceof LostConnectionException) {
                    $this->markLost($e->getMessage());
                }
                $reason = $this->lostReason();
                if ($level > 0 && $reason !== null) {
                    throw new LostConnectionException($reason, 0, $e);
                }
                if ($level === 0 && !$e instanceof QueryException && $e instanceof \PDOException) {
                    throw new QueryException('The database did not save the changes: ' . $e->getMessage(), 0, $e);
                }
                throw $e;
            } finally {
                $state['depth']--;
            }
            if ($level === 0) {
                $callbacks = $state['after'];
                $state['after'] = [];
                // A callback failure cannot roll back committed data or prevent other publications.
                $failure = null;
                foreach ($callbacks as [, $callback]) {
                    try {
                        $callback();
                    } catch (\Throwable $e) {
                        $failure ??= $e;
                    }
                }
                if ($failure !== null) {
                    throw $failure;
                }
            }
            return $result;
        } finally {
            if ($level === 0) {
                $state = ['depth' => 0, 'after' => [], 'lost' => null, 'guard' => null, 'connection' => null];
                if ($this->driver instanceof MySqlConnection) {
                    unset($GLOBALS['illuminate_maze_transactions_v1'][$this->driver->transactionIdentity()]);
                }
            }
        }
    }

    /** @param callable(): void $callback */
    public function afterCommit(callable $callback): void
    {
        $state =& $this->state();
        if ($state['depth'] === 0) {
            $this->assertTransactionOwnership();
            $callback();
        } else {
            $state['after'][] = [$state['depth'], $callback];
        }
    }

    public function active(): bool
    {
        return $this->state()['depth'] > 0;
    }

    /** Foreign transactions have no observable commit callback; never guess when to publish a job. */
    public function assertTransactionOwnership(): void
    {
        if (!$this->active() && $this->driver instanceof MySqlConnection) {
            $this->driver->assertNoForeignTransaction();
        }
    }

    protected function assertHealthy(): void
    {
        $lost = $this->lostReason();
        if ($lost !== null) {
            throw new LostConnectionException($lost); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }
    }

    protected function lostReason(): ?string
    {
        return $this->state()['lost'];
    }

    protected function markLost(string $reason): void
    {
        $state =& $this->state();
        $state['lost'] ??= $reason;
    }

    protected function savepoint(string $command, int $level): void
    {
        if ($this->driver->statement($command . ' illuminate_maze_savepoint_' . $level) === false) {
            $state =& $this->state();
            $state['lost'] = 'The transaction savepoint was lost; some changes may already have been committed.';
            throw new LostConnectionException($state['lost']); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }
    }
}
