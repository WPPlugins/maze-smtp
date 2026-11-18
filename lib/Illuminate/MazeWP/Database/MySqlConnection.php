<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Database;

defined('ABSPATH') || exit;

// Laravel 13.x: Illuminate\Database\MySqlConnection
/**
 * Wraps WordPress $wpdb for database operations.
 * This is the default driver for production environments.
 *
 * Inside a transaction the driver refuses to fail silently. A deadlock (MySQL error 1213) ends
 * the transaction in the database, and `$wpdb` answers a lost connection (2006) by reconnecting
 * and running the statement again outside any transaction; in both cases every later statement
 * would be saved on its own. So the driver throws a {@see LostConnectionException} and runs no
 * statement until the transaction is rolled back. A statement that timed out waiting for a lock
 * (1205) throws a {@see QueryException}; a refused `COMMIT` throws too.
 *
 * @since 0.2.0 Transaction errors throw.
 */
class MySqlConnection implements ConnectionInterface
{
    /**
     * The WordPress database connection.
     */
    protected \wpdb $wpdb;

    /**
     * The connection a transaction started on, while one is open.
     *
     * @since 0.2.0
     */
    protected ?int $transactionConnection = null;

    /**
     * Whether a transaction is open.
     *
     * @since 0.2.0
     */
    protected bool $inTransaction = false;

    /**
     * Why the database ended the open transaction, or null while it is alive.
     *
     * @since 0.2.0
     */
    protected ?string $transactionLost = null;

    /**
     * Create a new MySQL driver.
     */
    public function __construct(?\wpdb $wpdb = null)
    {
        if ($wpdb) {
            $this->wpdb = $wpdb;
        } else {
            global $wpdb;
            $this->wpdb = $wpdb;
        }
    }

    /**
     * Get the underlying wpdb instance.
     */
    public function getWpdb(): \wpdb
    {
        return $this->wpdb;
    }

    /** The shared resource identity is deliberately independent of a plugin's namespace. */
    public function transactionIdentity(): string
    {
        return 'wpdb:' . spl_object_id($this->wpdb);
    }

    /** Refuse to publish/start independent work inside an uncoordinated transaction. */
    public function assertNoForeignTransaction(): void
    {
        // Probe without committing: a savepoint exists only inside a transaction. Never take ownership
        // of a foreign transaction. Test doubles without a real mysqli handle retain their scripted API.
        if (($this->wpdb->dbh ?? null) instanceof \mysqli) {
            $foreign = $this->quietly(function (): bool {
                $name = 'maze_probe_' . bin2hex(random_bytes(8));
                if ($this->wpdb->query('SAVEPOINT ' . $name) === false) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- the identifier is a fixed prefix followed by random hexadecimal digits.
                    throw new QueryException('Cannot verify database transaction ownership.');
                }
                $released = $this->wpdb->query('RELEASE SAVEPOINT ' . $name); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- the identifier is generated immediately above, without caller input.
                if ($released === false && $this->lastErrno() !== 1305) {
                    throw new QueryException('Cannot verify database transaction ownership.');
                }
                $this->wpdb->last_error = '';
                return $released !== false;
            });
            if ($foreign) {
                throw new QueryException('A transaction is already owned by code outside this Maze unit of work.');
            }
        }
    }

    /**
     * {@inheritdoc}
     */
    public function select(string $query, array $bindings = []): array
    {
        $wpdb = $this->wpdb;
        $query = $this->prepareQuery($query, $bindings);

        $this->beforeStatement();
        $results = $wpdb->get_results($query, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- prepareQuery() binds values; SQL without bindings must be trusted, complete SQL. Custom-table adapter; callers own caching so transactional and locking reads stay fresh.
        $this->afterStatement();
        if ($this->lastError() !== '') {
            throw new QueryException('Database read failed: ' . $this->lastError()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        return $results ?: [];
    }

    /**
     * {@inheritdoc}
     */
    public function selectVar(string $query, array $bindings = []): mixed
    {
        $wpdb = $this->wpdb;
        $query = $this->prepareQuery($query, $bindings);

        $this->beforeStatement();
        $value = $wpdb->get_var($query); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- prepareQuery() binds values; SQL without bindings must be trusted, complete SQL. Custom-table adapter; callers own caching so transactional and locking reads stay fresh.
        $this->afterStatement();
        if ($this->lastError() !== '') {
            throw new QueryException('Database read failed: ' . $this->lastError()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        return $value;
    }

    /**
     * {@inheritdoc}
     */
    public function selectRow(string $query, array $bindings = []): ?array
    {
        $wpdb = $this->wpdb;
        $query = $this->prepareQuery($query, $bindings);

        $this->beforeStatement();
        $row = $wpdb->get_row($query, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- prepareQuery() binds values; SQL without bindings must be trusted, complete SQL. Custom-table adapter; callers own caching so transactional and locking reads stay fresh.
        $this->afterStatement();
        if ($this->lastError() !== '') {
            throw new QueryException('Database read failed: ' . $this->lastError()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        return $row ?: null;
    }

    /**
     * {@inheritdoc}
     */
    public function insert(string $table, array $data): int|false
    {
        $tableName = $this->getTable($table);
        $formats = $this->getFormats($data);

        $this->beforeStatement();
        $result = $this->wpdb->insert($tableName, $data, $formats);
        $this->afterStatement();

        if ($result === false) {
            return false;
        }

        return (int) $this->wpdb->insert_id;
    }

    /**
     * {@inheritdoc}
     */
    public function update(string $table, array $data, array $where): int|false
    {
        $tableName = $this->getTable($table);

        $this->beforeStatement();
        $result = $this->wpdb->update(
            $tableName,
            $data,
            $where,
            $this->getFormats($data),
            $this->getFormats($where)
        );
        $this->afterStatement();

        return $result === false ? false : (int) $result;
    }

    /**
     * {@inheritdoc}
     */
    public function delete(string $table, array $where): int|false
    {
        $tableName = $this->getTable($table);

        $this->beforeStatement();
        $result = $this->wpdb->delete(
            $tableName,
            $where,
            $this->getFormats($where)
        );
        $this->afterStatement();

        return $result === false ? false : (int) $result;
    }

    /**
     * {@inheritdoc}
     */
    public function statement(string $query, array $bindings = []): bool|int
    {
        $wpdb = $this->wpdb;
        $query = $this->prepareQuery($query, $bindings);

        $this->beforeStatement();
        $result = $wpdb->query($query); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- prepareQuery() binds values; SQL without bindings must be trusted, complete SQL. Custom-table statements may write; callers own cache invalidation.
        $this->afterStatement();

        return $result === false ? false : (int) $result;
    }

    /**
     * {@inheritdoc}
     *
     * @param literal-string $query Trusted SQL; pass external values to statement() as bindings.
     */
    public function raw(string $query): mixed
    {
        $query = $this->prepareQuery($query, []);
        $this->beforeStatement();
        $result = $this->wpdb->query($query); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- this explicit unprepared API accepts trusted SQL only; it never accepts bindings.
        $this->afterStatement();

        return $result;
    }

    /**
     * {@inheritdoc}
     */
    public function getPrefix(): string
    {
        return $this->wpdb->prefix;
    }

    /**
     * {@inheritdoc}
     */
    public function getTable(string $table): string
    {
        $name = $this->prefixTableName($table);
        if ($table === '' || preg_match('/^[a-zA-Z0-9_]+$/D', $name) !== 1) {
            throw new \InvalidArgumentException('Database table names must contain only letters, digits and underscores.');
        }

        return $name;
    }

    /**
     * {@inheritdoc}
     */
    public function getCharsetCollate(): string
    {
        return $this->wpdb->get_charset_collate();
    }

    /**
     * {@inheritdoc}
     *
     * @since 0.2.0 Throws when the database refuses to start the transaction.
     *
     * @throws QueryException
     */
    public function beginTransaction(): void
    {
        $this->assertNoForeignTransaction();
        if ($this->wpdb->query('START TRANSACTION') === false) {
            throw new QueryException('The database refused to start a transaction: ' . $this->wpdb->last_error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        $this->inTransaction         = true;
        $this->transactionLost       = null;
        $this->transactionConnection = $this->connectionId();
        $key = $this->transactionIdentity();
        if (isset($GLOBALS['illuminate_maze_transactions_v1'][$key])) {
            $guard = 'maze_guard_' . bin2hex(random_bytes(8));
            if ($this->wpdb->query('SAVEPOINT ' . $guard) === false) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- the guard identifier is a fixed prefix followed by random hexadecimal digits.
                $this->rollBack();
                throw new QueryException('Could not establish the transaction guard.');
            }
            $GLOBALS['illuminate_maze_transactions_v1'][$key]['guard'] = $guard;
            $GLOBALS['illuminate_maze_transactions_v1'][$key]['connection'] = $this->transactionConnection;
        }
    }

    /**
     * {@inheritdoc}
     *
     * @since 0.2.0 Throws when the changes were not saved.
     *
     * @throws LostConnectionException When the database ended the transaction on its own.
     * @throws QueryException           When the database refused the commit.
     */
    public function commit(): void
    {
        $this->checkTransactionGuard();
        if ($this->inTransaction && $this->transactionLost === null && $this->connectionId() !== $this->transactionConnection) {
            $this->transactionLost = self::CONNECTION_LOST;
        }

        if ($this->transactionLost !== null) {
            $reason = $this->transactionLost;
            $this->rollBack();

            throw new LostConnectionException($reason); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        $committed = $this->wpdb->query('COMMIT');
        $this->endTransaction();

        if ($committed === false) {
            throw new QueryException('The database did not save the changes: ' . $this->wpdb->last_error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }
    }

    /**
     * {@inheritdoc}
     */
    public function rollBack(): void
    {
        $this->endTransaction();
        $this->wpdb->query('ROLLBACK');
    }

    /**
     * Run database work without WordPress printing or logging its errors, for a caller that
     * reports a refused statement itself (for example by throwing). The error text stays readable
     * through {@see lastError()}.
     *
     * @since 0.2.0
     *
     * @template T
     * @param callable(): T $work The work.
     * @return T
     */
    public function quietly(callable $work): mixed
    {
        $previous               = $this->wpdb->suppress_errors(true);
        $this->wpdb->last_error = '';

        try {
            return $work();
        } finally {
            $this->wpdb->suppress_errors($previous);
        }
    }

    /**
     * What a transaction lost with its connection reports.
     *
     * @since 0.2.0
     * @var string
     */
    private const CONNECTION_LOST = 'The database connection was lost during a transaction; rollback cannot be guaranteed and some changes may have been committed.';

    /**
     * Refuse to run a statement once the database has ended the open transaction: it would be
     * saved on its own, outside any transaction.
     *
     * @since 0.2.0
     *
     * @throws LostConnectionException
     */
    protected function checkTransactionGuard(): void
    {
        $key = $this->transactionIdentity();
        if (isset($GLOBALS['illuminate_maze_transactions_v1'][$key])) {
            $state =& $GLOBALS['illuminate_maze_transactions_v1'][$key];
            if ($state['lost'] !== null) {
                throw new LostConnectionException($state['lost']); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            }
            if ($state['guard'] !== null) {
                $alive = $this->connectionId() === $state['connection'] && $this->quietly(function () use ($state): bool {
                    return $this->wpdb->query('RELEASE SAVEPOINT ' . $state['guard']) !== false; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- the shared state contains only the guard identifier generated in beginTransaction().
                });
                if (!$alive) {
                    $state['lost'] = 'The transaction boundary was lost; some changes may already have been committed by other code.';
                    throw new LostConnectionException($state['lost']); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
                }
            }
        }
    }

    protected function beforeStatement(): void
    {
        $this->checkTransactionGuard();
        if ($this->inTransaction && $this->transactionLost !== null) {
            throw new LostConnectionException($this->transactionLost); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }
    }

    /**
     * Inside a transaction, throw for the errors that end it or leave a statement undone.
     *
     * @since 0.2.0
     *
     * @throws LostConnectionException After a deadlock or a lost connection.
     * @throws QueryException           After a lock-wait timeout.
     */
    protected function afterStatement(): void
    {
        $key = $this->transactionIdentity();
        if (isset($GLOBALS['illuminate_maze_transactions_v1'][$key]) && $GLOBALS['illuminate_maze_transactions_v1'][$key]['guard'] !== null) {
            $state =& $GLOBALS['illuminate_maze_transactions_v1'][$key];
            $errno = $this->lastErrno();
            if ($this->connectionId() !== $state['connection'] || $errno === 1213) {
                $state['lost'] = 'The shared database transaction was lost; further work is refused.';
                throw new LostConnectionException($state['lost']); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            }
            // Keep the guard NEWER than every application savepoint. Releasing an older savepoint on
            // MariaDB can erase later savepoints, so release before the statement and recreate after it.
            $error = $this->wpdb->last_error;
            if ($this->quietly(fn (): bool => $this->wpdb->query('SAVEPOINT ' . $state['guard']) !== false) === false) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- the shared state contains only the guard identifier generated in beginTransaction().
                $state['lost'] = 'Could not renew the transaction guard; rollback cannot be guaranteed.';
                throw new LostConnectionException($state['lost']); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            }
            $this->wpdb->last_error = $error;
            if ($errno === 1205) {
                throw new QueryException('The database timed out waiting for a lock: ' . $error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            }
        }

        if (!$this->inTransaction) {
            return;
        }

        if ($this->connectionId() !== $this->transactionConnection) {
            $this->transactionLost = self::CONNECTION_LOST;
        } elseif ($this->lastErrno() === 1213) {
            $this->transactionLost = 'The database ended the transaction to resolve a deadlock; its changes were not saved.';
        } elseif ($this->lastErrno() === 1205) {
            throw new QueryException('The database timed out waiting for a lock: ' . $this->wpdb->last_error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        if ($this->transactionLost !== null) {
            throw new LostConnectionException($this->transactionLost); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }
    }

    /**
     * Forget the open transaction.
     *
     * @since 0.2.0
     */
    protected function endTransaction(): void
    {
        $key = $this->transactionIdentity();
        if (isset($GLOBALS['illuminate_maze_transactions_v1'][$key])) {
            $GLOBALS['illuminate_maze_transactions_v1'][$key]['guard'] = null;
            $GLOBALS['illuminate_maze_transactions_v1'][$key]['connection'] = null;
        }
        $this->inTransaction         = false;
        $this->transactionLost       = null;
        $this->transactionConnection = null;
    }

    /**
     * Identify the connection `$wpdb` is using now (the server's thread ID); it changes when
     * `$wpdb` reconnects.
     *
     * @since 0.2.0
     */
    protected function connectionId(): ?int
    {
        $handle = $this->wpdb->dbh ?? null;

        if ($handle instanceof \mysqli) {
            try {
                return (int) $handle->thread_id; // Reads the connection's server thread ID; no query runs. A reconnect must invalidate an open transaction.
            } catch (\Throwable) { // @phpstan-ignore catch.neverThrown (a closed mysqli object throws on property access)
                return null; // A closed connection: not the one the transaction started on.
            }
        }

        return is_object($handle) ? spl_object_id($handle) : null;
    }

    /**
     * The MySQL error number of the last statement, 0 when it succeeded or is unknown.
     *
     * @since 0.2.0
     */
    protected function lastErrno(): int
    {
        $handle = $this->wpdb->dbh ?? null;

        try {
            return $handle instanceof \mysqli ? (int) $handle->errno : 0; // Reads the last error number; no query runs. Transaction safety depends on detecting deadlocks and lock timeouts.
        } catch (\Throwable) { // @phpstan-ignore catch.neverThrown (a closed mysqli object throws on property access)
            return 0; // intentionally silent: a closed connection is caught by the connection check.
        }
    }

    /**
     * {@inheritdoc}
     */
    public function tableExists(string $table): bool
    {
        $wpdb = $this->wpdb;
        $tableName = $this->prefixTableName($table);
        $query = $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($tableName));
        if ($query === null || trim($query) === '') {
            throw new QueryException('The database query could not be prepared.');
        }
        $result = $wpdb->get_var($query); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the fixed template is prepared with esc_like() above and checked before execution. Adapter metadata must observe tables created or dropped earlier in this request.

        return $result === $tableName;
    }

    /**
     * {@inheritdoc}
     */
    public function getTableColumns(string $table): array
    {
        $wpdb = $this->wpdb;
        $tableName = $this->prefixTableName($table);
        $query = $wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION',
            $tableName
        );
        if ($query === null || trim($query) === '') {
            throw new QueryException('The database query could not be prepared.');
        }

        return $wpdb->get_col($query); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is bound as a value in the fixed metadata query above; preparation is checked before execution. Adapter metadata must observe columns changed by migrations in this request.
    }

    /**
     * {@inheritdoc}
     */
    public function lastInsertId(): int
    {
        return (int) $this->wpdb->insert_id;
    }

    /**
     * {@inheritdoc}
     */
    public function lastError(): string
    {
        return $this->wpdb->last_error;
    }

    /** Prefix a literal metadata name; callers interpolating SQL must use validated getTable(). */
    private function prefixTableName(string $table): string
    {
        return str_starts_with($table, $this->wpdb->prefix) ? $table : $this->wpdb->prefix . $table;
    }

    /**
     * Bind runtime values once and refuse failed preparation before any query or transaction probe.
     * A query without bindings must already be complete, trusted SQL, as required by the connection API.
     *
     * @param array<mixed> $bindings Values for the SQL placeholders.
     */
    protected function prepareQuery(string $query, array $bindings): string
    {
        if (trim($query) === '') {
            throw new QueryException('The database query must not be empty.');
        }

        if ($bindings === []) {
            return $query;
        }

        $wpdb = $this->wpdb;
        $prepared = $wpdb->prepare($query, ...$bindings); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the SQL template comes from the grammar or a trusted caller; runtime values are supplied separately as bindings.
        if ($prepared === null || trim($prepared) === '') {
            throw new QueryException('The database query could not be prepared.');
        }

        return $prepared;
    }

    /**
     * Determine the format strings for wpdb methods.
     *
     * @param array<string, mixed> $data
     * @return array<string>
     */
    protected function getFormats(array $data): array
    {
        $formats = [];
        foreach ($data as $value) {
            if (is_int($value)) {
                $formats[] = '%d';
            } elseif (is_float($value)) {
                $formats[] = '%f';
            } else {
                $formats[] = '%s';
            }
        }
        return $formats;
    }
}
