<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Cache;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\ConnectionInterface;
use Illuminate\MazeSmtp\Database\MySqlConnection;

// Laravel 13.x: Illuminate\Cache\DatabaseLock
/**
 * Named locks: one request at a time works on something that is not a row (an import run, a sync,
 * a scheduled task).
 *
 * On MySQL this is `GET_LOCK()` taken without waiting. The lock belongs to the database connection,
 * so it is released when the work ends and, should the request die, when its connection closes.
 * Names are prefixed with the plugin's slug and hashed with the database's name, so two plugins, or
 * two sites on one database server, never share a lock. SQLite lets one writer in at a time, so
 * there `attempt()` always runs the work.
 *
 * @since 0.2.0
 */
class DatabaseLock
{
    /**
     * @since 0.2.0
     *
     * @param ConnectionInterface $driver The database driver.
     * @param string          $prefix What every name is prefixed with, normally the plugin's slug.
     */
    public function __construct(protected ConnectionInterface $driver, protected string $prefix = '')
    {
    }

    /**
     * Run the work while holding the named lock, or answer at once when another request holds it.
     *
     * @since 0.2.0
     *
     * @template T
     * @param string        $name A name unique to what is worked on, for example `import:<uid>`.
     * @param callable(): T $work The work.
     * @return array{0: bool, 1: T|null} Whether the lock was taken, and what the work returned.
     */
    public function attempt(string $name, callable $work): array
    {
        if (!$this->driver instanceof MySqlConnection) {
            return [true, $work()];
        }

        $key = $this->prefix . ':' . $name;
        if ((string) $this->driver->selectVar('SELECT GET_LOCK(MD5(CONCAT(DATABASE(), %s)), 0)', [$key]) !== '1') {
            return [false, null];
        }

        try {
            return [true, $work()];
        } finally {
            try {
                $this->driver->selectVar('SELECT RELEASE_LOCK(MD5(CONCAT(DATABASE(), %s)))', [$key]);
            } catch (\Throwable) {
                // intentionally silent: the lock ends with the connection anyway, and the work's own
                // exception, if any, is the one to report.
            }
        }
    }
}
