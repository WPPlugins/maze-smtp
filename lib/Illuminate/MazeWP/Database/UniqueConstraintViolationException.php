<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Database;

defined('ABSPATH') || exit;

// Laravel 13.x: Illuminate\Database\UniqueConstraintViolationException
/**
 * A write would have given two rows the same value in a unique index.
 *
 * `key()` names the index on MySQL and MariaDB, and the columns (comma-separated) on SQLite, which
 * does not report the index's name.
 *
 * @since 0.2.0
 */
class UniqueConstraintViolationException extends QueryException
{
    /**
     * The index (MySQL) or columns (SQLite) the write collided on.
     *
     * @since 0.2.0
     */
    protected string $key;

    /**
     * @since 0.2.0
     *
     * @param string          $key      The index or columns.
     * @param string          $message  What happened.
     * @param \Throwable|null $previous The exception the driver raised, if any.
     */
    public function __construct(string $key, string $message = '', ?\Throwable $previous = null)
    {
        $this->key = $key;
        parent::__construct($message !== '' ? $message : sprintf('Another row already has this %s.', $key), 0, $previous);
    }

    /**
     * The index (MySQL) or columns (SQLite) the write collided on.
     *
     * @since 0.2.0
     */
    public function key(): string
    {
        return $this->key;
    }

    /**
     * Read the index or columns from a database error message, or null when the message is not a
     * unique-key violation: MySQL and MariaDB say `Duplicate entry '…' for key '[table.]name'`,
     * SQLite says `UNIQUE constraint failed: table.column[, table.column]`.
     *
     * @since 0.2.0
     *
     * @param string $error The driver's error message.
     */
    public static function keyFrom(string $error): ?string
    {
        if (preg_match("/Duplicate entry '.*' for key '(?:[^']*\\.)?([^'.]+)'/s", $error, $m) === 1) {
            return $m[1];
        }

        if (preg_match('/UNIQUE constraint failed: ([^\r\n]+)/', $error, $m) === 1) {
            $columns = array_map(static fn (string $column): string => (string) preg_replace('/^.*\./', '', trim($column)), explode(',', $m[1]));

            return implode(',', $columns);
        }

        return null;
    }
}
