<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Foundation;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\ConnectionInterface;
use Illuminate\MazeSmtp\Foundation\Application;

// Maze-native: WordPress uninstall cleanup of custom tables and shared rows
/**
 * Removes a plugin's database footprint on uninstall.
 *
 * Usable from a bare uninstall.php: pass a driver and no application needs to be booted.
 */
class Uninstaller
{
    /**
     * Tables shared by every Illuminate Maze plugin on the site (without prefix).
     *
     * @var array<string>
     */
    public const SHARED_TABLES = ['illuminate_maze_options', 'illuminate_maze_jobs', 'illuminate_maze_revisions', 'illuminate_maze_migrations'];

    /**
     * Options-table scopes a plugin owns besides its slug: rows whose `plugin` is `<slug>:<scope>`
     * (the cache store and the rate limiter keep theirs apart from the plugin's settings).
     *
     * @since 0.2.0
     * @var list<string>
     */
    public const OPTION_SCOPES = ['cache', 'rate_limit'];

    /**
     * The database driver.
     */
    protected ConnectionInterface $driver;

    /**
     * Create a new uninstaller instance.
     *
     * @param ConnectionInterface|null $driver The driver to use; resolved from the container when omitted
     */
    public function __construct(?ConnectionInterface $driver = null)
    {
        $this->driver = $driver ?? Application::getInstance()->make(ConnectionInterface::class);
    }

    /**
     * Drop the specified tables.
     *
     * @param array<string> $tables Table names relative to prefix (e.g. 'myplugin_tasks')
     */
    public function dropTables(array $tables): void
    {
        foreach ($tables as $table) {
            $table = $this->validateTableName($table);
            $tableName = $this->driver->getTable($table);
            $result = $this->driver->statement("DROP TABLE IF EXISTS `{$tableName}`");

            if ($result === false) {
                $this->reportFailure("Illuminate Maze Uninstaller Error: Failed to drop table {$tableName}. Error: " . $this->driver->lastError());
            }
        }
    }

    /**
     * Remove rows from a shared table for a specific plugin.
     *
     * @param string $table      The table name relative to prefix (e.g. 'illuminate_maze_jobs')
     * @param string $pluginSlug The plugin identifier
     */
    public function clearSharedData(string $table, string $pluginSlug): void
    {
        $table = $this->validateTableName($table);

        $result = $this->driver->delete($table, ['plugin' => $pluginSlug]);
        if ($table === 'illuminate_maze_options') {
            $result = $this->clearOptionScopes($pluginSlug) === false ? false : $result;
        }

        if ($result === false) {
            $tableName = $this->driver->getTable($table);
            $this->reportFailure("Illuminate Maze Uninstaller Error: Failed to clear shared data from {$tableName}. Error: " . $this->driver->lastError());
        }
    }

    /**
     * Remove migration entries for a specific plugin.
     */
    public function removeMigrations(string $pluginSlug): void
    {
        $result = $this->driver->delete('illuminate_maze_migrations', ['plugin' => $pluginSlug]);

        if ($result === false) {
            $this->reportFailure("Illuminate Maze Uninstaller Error: Failed to remove migrations for {$pluginSlug}. Error: " . $this->driver->lastError());
        }
    }

    /**
     * Delete options for a specific plugin from the illuminate_maze_options table.
     *
     * @param string $pluginSlug The plugin slug to clear options for
     */
    public function clearOptions(string $pluginSlug): void
    {
        $result = $this->driver->delete('illuminate_maze_options', ['plugin' => $pluginSlug]);
        $result = $this->clearOptionScopes($pluginSlug) === false ? false : $result;

        if ($result === false) {
            $this->reportFailure("Illuminate Maze Uninstaller Error: Failed to clear options for {$pluginSlug}. Error: " . $this->driver->lastError());
        }
    }

    /**
     * Delete the plugin's cache and rate-limit rows from the options table.
     *
     * @since 0.2.0
     *
     * @param string $pluginSlug The plugin slug.
     * @return bool False when a delete failed.
     */
    protected function clearOptionScopes(string $pluginSlug): bool
    {
        $ok = true;
        foreach (self::OPTION_SCOPES as $scope) {
            $ok = $this->driver->delete('illuminate_maze_options', ['plugin' => $pluginSlug . ':' . $scope]) !== false && $ok;
        }

        return $ok;
    }

    /**
     * Delete specific option keys for a plugin from the illuminate_maze_options table.
     *
     * @param string        $pluginSlug The plugin slug
     * @param array<string> $keys       Option names to delete
     */
    public function deleteOptions(string $pluginSlug, array $keys): void
    {
        foreach ($keys as $key) {
            $result = $this->driver->delete('illuminate_maze_options', [
                'plugin'      => $pluginSlug,
                'option_name' => $key,
            ]);

            if ($result === false) {
                $this->reportFailure("Illuminate Maze Uninstaller Error: Failed to delete option '{$key}' for {$pluginSlug}. Error: " . $this->driver->lastError());
            }
        }
    }

    /**
     * Delete the plugin's rows from the shared `illuminate_maze_revisions` table. That table records each revision
     * under its model class (`model_type`), not under a plugin slug, so the plugin names the namespace its models
     * live in, for example `MyPlugin\Models\` or `MyPlugin\`. Nothing happens when the table does not exist.
     *
     * Without this, a deleted plugin's revisions stay on the site and keep {@see dropSharedTablesIfUnused()} from
     * ever dropping the shared tables.
     *
     * @since 0.8.0
     *
     * @param string $modelNamespace The namespace prefix of the plugin's model classes.
     *
     * @throws \InvalidArgumentException When the namespace is not a PHP namespace.
     */
    public function clearRevisions(string $modelNamespace): void
    {
        $namespace = trim($modelNamespace, '\\');
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $namespace) !== 1) {
            throw new \InvalidArgumentException(
                sprintf('Invalid model namespace: %s', $modelNamespace) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            );
        }

        if (!$this->driver->tableExists('illuminate_maze_revisions')) {
            return;
        }

        $table   = $this->driver->getTable('illuminate_maze_revisions');
        $escape  = \Illuminate\MazeSmtp\Database\Query\Grammars\Grammar::LIKE_ESCAPE;
        $pattern = \Illuminate\MazeSmtp\Database\Query\Grammars\Grammar::escapeLike($namespace . '\\') . '%';

        $result = $this->driver->statement(
            "DELETE FROM `{$table}` WHERE model_type LIKE %s ESCAPE '{$escape}'",
            [$pattern]
        );

        if ($result === false) {
            $this->reportFailure("Illuminate Maze Uninstaller Error: Failed to clear revisions for {$namespace}. Error: " . $this->driver->lastError());
        }
    }

    /**
     * Delete WordPress options and transients whose names start with the given prefix.
     *
     * Covers `{prefix}*`, `_transient_{prefix}*`, `_transient_timeout_{prefix}*` and the
     * site-transient equivalents in the site's options table.
     *
     * @param string $prefix The option-name prefix (e.g. 'my_plugin_')
     */
    public function deleteWordPressOptions(string $prefix): void
    {
        if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $prefix)) {
            throw new \InvalidArgumentException(
                sprintf('Invalid option prefix: %s. Only alphanumeric characters, underscores and dashes are allowed.', $prefix) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            );
        }

        $table = $this->driver->getTable('options');

        foreach (['', '_transient_', '_transient_timeout_', '_site_transient_', '_site_transient_timeout_'] as $namespace) {
            // Escape LIKE wildcards so underscores in the prefix match literally.
            $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $namespace . $prefix) . '%';

            $result = $this->driver->statement(
                "DELETE FROM `{$table}` WHERE option_name LIKE %s",
                [$like]
            );

            if ($result === false) {
                $this->reportFailure("Illuminate Maze Uninstaller Error: Failed to delete options matching {$namespace}{$prefix}*. Error: " . $this->driver->lastError());
            }
        }
    }

    /**
     * Drop the framework's shared tables when no plugin has migration records left.
     *
     * Call after removeMigrations(); another Illuminate Maze plugin's rows keep the tables alive.
     *
     * @return bool True when the shared tables were dropped
     */
    public function dropSharedTablesIfUnused(): bool
    {
        // Under the migrations lock, so a plugin activating meanwhile cannot have its tables dropped mid-install.
        [$locked, $dropped] = (new \Illuminate\MazeSmtp\Cache\DatabaseLock($this->driver, 'illuminate_maze'))
            ->attempt('migrations', function (): bool {
                if ($this->sharedDataRemains()) {
                    return false;
                }

                $this->dropTables(self::SHARED_TABLES);

                return true;
            });

        return $locked && $dropped === true;
    }

    /**
     * Whether any plugin still has data in the shared tables: a settings/cache/transient row, a job, a
     * revision, or a migration record not owned by `core`. Ownership is read from the data itself, so a
     * plugin that never ran a migration of its own still counts; a table that cannot be read counts as in use.
     *
     * @since 0.2.0 Checks the data, not only migration records; before, a missing migrations table meant "drop".
     */
    protected function sharedDataRemains(): bool
    {
        $checks = [
            'illuminate_maze_options'    => '',
            'illuminate_maze_jobs'       => '',
            'illuminate_maze_revisions'  => '',
            'illuminate_maze_migrations' => " WHERE plugin <> 'core'",
        ];

        foreach ($checks as $table => $where) {
            if (!$this->driver->tableExists($table)) {
                continue;
            }

            $count = $this->driver->selectVar('SELECT COUNT(*) FROM `' . $this->driver->getTable($table) . '`' . $where);
            if ($count === null || (int) $count > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Full cleanup for a plugin: remove tables, migrations, options, and shared data.
     *
     * @since 0.8.0 Takes the model namespace whose revisions are cleared.
     *
     * @param string        $pluginSlug     The plugin slug
     * @param array<string> $tables         Plugin-specific table names (without prefix)
     * @param string|null   $modelNamespace The plugin's model namespace; its rows in `illuminate_maze_revisions` are
     *                                      cleared ({@see clearRevisions()}). Null leaves revisions alone.
     */
    public function fullCleanup(string $pluginSlug, array $tables = [], ?string $modelNamespace = null): void
    {
        // Drop plugin-specific tables
        if (!empty($tables)) {
            $this->dropTables($tables);
        }

        // Clear migration records
        $this->removeMigrations($pluginSlug);

        // Clear plugin options
        $this->clearOptions($pluginSlug);

        // Clear jobs (only plugins using the queue component create this table)
        if ($this->driver->tableExists('illuminate_maze_jobs')) {
            $this->clearSharedData('illuminate_maze_jobs', $pluginSlug);
        }

        if ($modelNamespace !== null) {
            $this->clearRevisions($modelNamespace);
        }
    }

    /**
     * Record a step that failed. Uninstalling runs without the plugin booted, so there is no log
     * channel; the message goes to PHP's error log, and only while `WP_DEBUG` is on.
     *
     * @since 0.2.0
     */
    protected function reportFailure(string $message): void
    {
        if (\defined('WP_DEBUG') && WP_DEBUG) {
            error_log($message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- uninstall runs without the plugin booted; PHP's log is the only place left, and only while debugging.
        }
    }

    /**
     * Validate a table name to prevent SQL injection.
     *
     * @throws \InvalidArgumentException If the table name is invalid
     */
    protected function validateTableName(string $table): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table)) {
            throw new \InvalidArgumentException(
                sprintf('Invalid table name: %s. Only alphanumeric characters and underscores are allowed.', $table) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            );
        }
        return $table;
    }
}
