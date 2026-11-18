<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Support\Facades;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\ConnectionInterface;
use Illuminate\MazeSmtp\Database\QueryException;
use Illuminate\MazeSmtp\Database\Schema\Blueprint;
use Illuminate\MazeSmtp\Database\SQLiteConnection;
use Illuminate\MazeSmtp\Foundation\Application;

// Laravel 13.x: Illuminate\Support\Facades\Schema
/**
 * Creates, alters and drops the plugin's custom tables. On MySQL tables are created with WordPress's
 * `dbDelta()`; on SQLite with plain DDL.
 */
class Schema
{
    /**
     * Get the database driver.
     *
     * Resolved from the container on every call: the container owns the driver's lifetime, and a
     * cached copy would outlive a re-bound driver (a test giving each case its own database).
     */
    protected static function driver(): ConnectionInterface
    {
        return Application::getInstance()->make(ConnectionInterface::class);
    }

    /**
     * Get the table prefix.
     */
    public static function prefix(): string
    {
        return static::driver()->getPrefix();
    }

    /**
     * Get prefixed table name.
     */
    public static function tableName(string $table): string
    {
        return static::prefix() . $table;
    }

    // Differs from Laravel: on MySQL the table is created through WordPress's dbDelta(), with the site's charset and collation
    /**
     * Create a new table.
     *
     * @param string $table The table name (without prefix)
     * @param callable(Blueprint): void $callback
     */
    public static function create(string $table, callable $callback): void
    {
        $blueprint = new Blueprint(static::tableName($table));
        $callback($blueprint);

        // SQLite has no dbDelta() equivalent and can't parse MySQL-flavoured
        // DDL (AUTO_INCREMENT combined with a separate PRIMARY KEY clause,
        // inline KEY/INDEX definitions), so it gets its own statement path
        // built directly from the blueprint's structured column/index data.
        if (static::driver() instanceof SQLiteConnection) {
            foreach ($blueprint->toSqliteStatements() as $statement) {
                static::execute($statement);
            }
            return;
        }

        $sql = $blueprint->toSql();
        $charset = static::driver()->getCharsetCollate();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        \dbDelta($sql . ' ENGINE=' . $blueprint->getEngine() . ' ' . $charset);

        // dbDelta() reports nothing on failure: the table existing afterwards is the proof.
        if (!static::driver()->tableExists($table)) {
            throw new QueryException(sprintf('Creating the table %s failed: %s', static::tableName($table), static::driver()->lastError() ?: 'dbDelta() did not create it')); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }
    }

    /**
     * Run one DDL statement; a statement the database refuses throws, so a migration never records a
     * schema change that did not happen.
     *
     * @since 0.2.0
     *
     * @throws QueryException
     */
    protected static function execute(string $sql): void
    {
        if (static::driver()->statement($sql) === false) {
            throw new QueryException(sprintf('Schema statement failed: %s (%s)', static::driver()->lastError(), $sql)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }
    }

    /**
     * The storage engine of an existing table (`InnoDB`, `MyISAM`, …), for a status screen that
     * warns when a table cannot honour transactions. Null on SQLite and for a table that does not
     * exist.
     *
     * @since 0.2.0
     *
     * @param string $table The table name (without prefix)
     */
    public static function engineOf(string $table): ?string
    {
        if (static::driver() instanceof SQLiteConnection) {
            return null;
        }

        $engine = static::driver()->selectVar(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            [static::tableName($table)]
        );

        return is_string($engine) && $engine !== '' ? $engine : null;
    }

    /**
     * Modify an existing table.
     *
     * @param string $table The table name (without prefix)
     * @param callable(Blueprint): void $callback
     */
    public static function table(string $table, callable $callback): void
    {
        $blueprint = new Blueprint(static::tableName($table), true);
        $callback($blueprint);

        // SQLite takes one ADD COLUMN per statement and has no ADD INDEX clause, so an alteration
        // uses the SQLite statement path like a creation does.
        $statements = static::driver() instanceof SQLiteConnection
            ? $blueprint->toSqliteAlterStatements()
            : $blueprint->getStatements();

        foreach ($statements as $statement) {
            static::execute($statement);
        }
    }

    /**
     * Drop a table.
     */
    public static function drop(string $table): void
    {
        static::execute(
            sprintf('DROP TABLE IF EXISTS `%s`', static::tableName($table))
        );
    }

    /**
     * Drop a table if it exists.
     */
    public static function dropIfExists(string $table): void
    {
        static::drop($table);
    }

    /**
     * Rename a table.
     */
    public static function rename(string $from, string $to): void
    {
        static::execute(
            sprintf(
                'ALTER TABLE `%s` RENAME TO `%s`',
                static::tableName($from),
                static::tableName($to)
            )
        );
    }

    /**
     * Check if a table exists.
     */
    public static function hasTable(string $table): bool
    {
        return static::driver()->tableExists($table);
    }

    /**
     * Check if a column exists.
     */
    public static function hasColumn(string $table, string $column): bool
    {
        $columns = static::getColumnListing($table);
        return in_array($column, $columns, true);
    }

    /**
     * Get the column listing.
     *
     * @return array<string>
     */
    public static function getColumnListing(string $table): array
    {
        return static::driver()->getTableColumns($table);
    }

    /**
     * Validate a database identifier (table or column name).
     *
     * Prevents SQL injection through malicious identifiers.
     */
    public static function validateIdentifier(string $identifier): string
    {
        // Only allow alphanumeric characters, underscores, and hyphens
        // Must start with a letter or underscore
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_-]*$/', $identifier)) {
            throw new \InvalidArgumentException(
                sprintf('Invalid database identifier: %s', $identifier) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            );
        }

        // Check for reserved words or dangerous patterns
        $reserved = ['--', ';', '/*', '*/', 'DROP', 'DELETE', 'TRUNCATE', 'INSERT', 'UPDATE'];
        $upperIdentifier = strtoupper($identifier);
        foreach ($reserved as $word) {
            if (str_contains($upperIdentifier, $word)) {
                throw new \InvalidArgumentException(
                    sprintf('Identifier contains reserved pattern: %s', $identifier) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
                );
            }
        }

        return $identifier;
    }

    /**
     * Drop all columns from a table.
     *
     * @param array<string> $columns
     */
    public static function dropColumns(string $table, array $columns): void
    {
        $tableName = static::tableName(static::validateIdentifier($table));

        foreach ($columns as $column) {
            $safeColumn = static::validateIdentifier($column);

            // SQLite refuses to drop a column an index still references; MySQL drops the index itself.
            if (static::driver() instanceof SQLiteConnection) {
                static::dropSqliteIndexesOn($tableName, $safeColumn);
            }

            static::execute(
                sprintf("ALTER TABLE `%s` DROP COLUMN `%s`", $tableName, $safeColumn)
            );
        }
    }

    /**
     * Drop every SQLite index that includes a column, ahead of dropping the column.
     *
     * @param string $tableName Prefixed table name.
     * @param string $column    Column about to be dropped.
     */
    protected static function dropSqliteIndexesOn(string $tableName, string $column): void
    {
        foreach (static::driver()->select(sprintf('PRAGMA index_list(`%s`)', $tableName)) as $index) {
            $index = (array) $index;
            $name  = (string) ($index['name'] ?? '');
            if ($name === '' || str_starts_with($name, 'sqlite_autoindex_')) {
                continue;
            }

            $columns = array_map(
                static fn ($row): string => (string) (((array) $row)['name'] ?? ''),
                static::driver()->select(sprintf('PRAGMA index_info(`%s`)', $name))
            );

            if (in_array($column, $columns, true)) {
                static::execute(sprintf('DROP INDEX IF EXISTS `%s`', $name));
            }
        }
    }
}
