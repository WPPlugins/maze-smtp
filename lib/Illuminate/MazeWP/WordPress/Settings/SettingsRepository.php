<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Settings;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\ConnectionInterface;
use Illuminate\MazeSmtp\Database\MySqlConnection;
use Illuminate\MazeSmtp\Foundation\Application;

// Maze-native: settings in a custom table instead of the Options API
/**
 * Multi-purpose data store backed by the shared `illuminate_maze_options` table.
 * Supports settings, entities, logs, cache and transients -- all scoped by
 * plugin slug. The `type` column categorises rows; `ref_id` allows multiple
 * rows per option_name (e.g. one log blob per connection); `expires_at`
 * enables automatic pruning for transient/log data.
 */
class SettingsRepository
{
    /** Expired rows are swept on one transient write in this many. */
    protected const PRUNE_LOTTERY = 100;

    protected string $plugin;

    protected ConnectionInterface $driver;

    protected string $tableName;

    /** @var array<string, mixed>|null */
    protected ?array $cache = null;

    /**
     * Setting keys this request already looked for and found absent, so a second read
     * costs nothing. Cleared for a key when it is written or deleted.
     *
     * @since 0.2.0
     * @var array<string, true>
     */
    protected array $missing = [];

    /**
     * True once the options table was seen this request; the check is never repeated
     * after that (a table that appears later is still found, one that vanishes is not).
     *
     * @since 0.2.0
     */
    protected bool $tableSeen = false;

    /**
     * True while the autoloaded settings are owed: {@see deferAutoload()} postpones the load to the first read,
     * so a request that never reads a setting runs no query for them.
     *
     * @since 0.5.0
     */
    protected bool $autoloadPending = false;

    /**
     * Set by {@see deferAutoload()}: a site switch makes the autoloaded settings owed again.
     *
     * @since 0.5.0
     */
    protected bool $autoloadDeferred = false;

    /**
     * @param string                   $plugin The plugin slug the rows belong to.
     * @param ConnectionInterface|null $driver The plugin's connection; the global application's when null.
     *
     * @since 0.2.0 Takes the connection; the table name follows the current site (switch_to_blog()).
     */
    public function __construct(string $plugin, ?ConnectionInterface $driver = null)
    {
        $this->plugin = $plugin;
        $this->driver = $driver ?? Application::getInstance()->make(ConnectionInterface::class);
        $this->tableName = $this->driver->getTable('illuminate_maze_options');
    }

    /**
     * Keep the prefixed table name in step with the current site: after switch_to_blog() the prefix differs,
     * and so do the rows this request has remembered.
     */
    protected function syncSite(): void
    {
        $table = $this->driver->getTable('illuminate_maze_options');
        if ($table !== $this->tableName) {
            $this->tableName = $table;
            $this->cache     = null;
            $this->missing   = [];
            $this->tableSeen = false;
            $this->autoloadPending = $this->autoloadDeferred;
        }
    }

    /**
     * Load the autoloaded settings on the first read instead of now. The settings singleton is built this way,
     * so resolving it costs nothing and a request that reads no setting runs no settings query.
     *
     * @since 0.5.0
     */
    public function deferAutoload(): static
    {
        $this->autoloadDeferred = true;
        $this->autoloadPending  = $this->cache === null;

        return $this;
    }

    /**
     * Run the deferred autoload, once.
     *
     * @since 0.5.0
     */
    protected function autoloadIfPending(): void
    {
        if ($this->autoloadPending) {
            $this->loadAutoloaded();
        }
    }

    // ---------------------------------------------------------------
    //  Settings (type = 'setting', ref_id = 0)
    // ---------------------------------------------------------------

    public function get(string $key, mixed $default = null): mixed
    {
        $this->syncSite();
        $this->autoloadIfPending();

        if ($this->cache !== null && array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        if (isset($this->missing[$key]) || !$this->tableExists()) {
            return $default;
        }

        $value = $this->driver->selectVar(
            "SELECT option_value FROM {$this->tableName} WHERE plugin = %s AND option_name = %s AND ref_id = 0",
            [$this->plugin, $key]
        );

        if ($value === null) {
            $this->missing[$key] = true;

            return $default;
        }

        $value = $this->maybeUnserialize($value);
        if ($this->cache !== null) {
            $this->cache[$key] = $value;
        }

        return $value;
    }

    /**
     * Fetch several settings in one query so the following {@see get()} calls are served
     * from memory: keys already cached or known to be absent are skipped, the rest are
     * read with one `IN (…)` query, and the ones the table does not hold are remembered as
     * absent.
     *
     * @since 0.2.0
     *
     * @param list<string> $keys Setting keys (`ref_id` 0).
     */
    public function preload(array $keys): void
    {
        $this->syncSite();
        $this->autoloadIfPending();
        $this->cache ??= [];

        $wanted = [];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $this->cache) && !isset($this->missing[$key])) {
                $wanted[$key] = true;
            }
        }

        if ($wanted === [] || !$this->tableExists()) {
            return;
        }

        $names        = array_keys($wanted);
        $placeholders = implode(', ', array_fill(0, count($names), '%s'));
        $rows         = $this->driver->select(
            "SELECT option_name, option_value FROM {$this->tableName} WHERE plugin = %s AND ref_id = 0 AND option_name IN ({$placeholders})",
            array_merge([$this->plugin], $names)
        );

        foreach ($rows ?: [] as $row) {
            $this->cache[$row['option_name']] = $this->maybeUnserialize($row['option_value']);
            unset($wanted[$row['option_name']]);
        }

        foreach (array_keys($wanted) as $absent) {
            $this->missing[$absent] = true;
        }
    }

    public function set(string $key, mixed $value, string $autoload = 'yes'): bool
    {
        if (!$this->tableExists()) {
            return false;
        }

        $serialized = $this->encode($value);

        $exists = $this->driver->selectVar(
            "SELECT id FROM {$this->tableName} WHERE plugin = %s AND option_name = %s AND ref_id = 0",
            [$this->plugin, $key]
        );

        if ($exists) {
            $result = $this->driver->update(
                'illuminate_maze_options',
                ['option_value' => $serialized, 'autoload' => $autoload],
                ['plugin' => $this->plugin, 'option_name' => $key, 'ref_id' => 0]
            );
        } else {
            $result = $this->driver->insert('illuminate_maze_options', [
                'plugin'       => $this->plugin,
                'version'      => '1.0.0',
                'option_name'  => $key,
                'option_value' => $serialized,
                'autoload'     => $autoload,
                'type'         => 'setting',
                'ref_id'       => 0,
            ]);

            // Another request inserted the key between the check and the insert: write over it.
            if ($result === false) {
                $result = $this->driver->update(
                    'illuminate_maze_options',
                    ['option_value' => $serialized, 'autoload' => $autoload],
                    ['plugin' => $this->plugin, 'option_name' => $key, 'ref_id' => 0]
                );
            }
        }

        // Only a write the database took changes what this request reads back.
        if ($result === false) {
            $this->forget($key);
            return false;
        }

        if ($this->cache !== null) {
            $this->cache[$key] = $value;
        }
        unset($this->missing[$key]);

        return true;
    }

    public function delete(string $key): bool
    {
        if (!$this->tableExists()) {
            return false;
        }

        $result = $this->driver->delete('illuminate_maze_options', [
            'plugin'      => $this->plugin,
            'option_name' => $key,
            'ref_id'      => 0,
        ]);

        if ($this->cache !== null) {
            unset($this->cache[$key]);
        }
        unset($this->missing[$key]);

        return $result !== false;
    }

    /** @return array<string, mixed> */
    public function all(Schema $schema): array
    {
        $settings = [];
        foreach ($schema->getFields() as $key => $field) {
            $fieldArray     = $field->toArray();
            $default        = $fieldArray['default'] ?? null;
            $settings[$key] = $this->get($key, $default);
        }
        return $settings;
    }

    /**
     * Read every autoloaded setting of the plugin with one query.
     *
     * @since 0.5.0 Skips the separate table check: the read itself proves the table is there, and only a failed
     *              read asks whether the table exists (a missing table reads as no settings).
     */
    public function loadAutoloaded(): void
    {
        $this->syncSite();
        $this->autoloadPending = false;

        $query    = "SELECT option_name, option_value FROM {$this->tableName} WHERE plugin = %s AND autoload = %s AND ref_id = 0";
        $bindings = [$this->plugin, 'yes'];

        if ($this->tableSeen) {
            $results = $this->driver->select($query, $bindings);
        } else {
            try {
                $results = $this->quietly(fn (): array => $this->driver->select($query, $bindings));
            } catch (\Throwable $e) {
                if (!$this->tableExists()) {
                    $this->cache = [];
                    return;
                }
                throw $e;
            }
            $this->tableSeen = true;
        }

        $this->cache = [];
        if ($results) {
            foreach ($results as $row) {
                $this->cache[$row['option_name']] = $this->maybeUnserialize($row['option_value']);
            }
        }
    }

    public function getFrom(string $plugin, string $key, mixed $default = null): mixed
    {
        if (!$this->tableExists()) {
            return $default;
        }

        $value = $this->driver->selectVar(
            "SELECT option_value FROM {$this->tableName} WHERE plugin = %s AND option_name = %s AND ref_id = 0",
            [$plugin, $key]
        );

        return $value !== null ? $this->maybeUnserialize($value) : $default;
    }

    // ---------------------------------------------------------------
    //  Ref-scoped data (entity / log rows with ref_id > 0)
    // ---------------------------------------------------------------

    /**
     * Store a value keyed by (option_name, ref_id). Upserts.
     *
     * The options table is the ecosystem's central store for a plugin's settings, transients
     * and *small, bounded* datasets (an entity list, a capped per-record log); anything large
     * or queried by column gets a table and a Model.
     */
    public function setWithRef(string $key, int $refId, mixed $value, string $type = 'log', ?string $expiresAt = null): bool
    {
        if (!$this->tableExists()) {
            return false;
        }

        $serialized = $this->encode($value);

        $exists = $this->driver->selectVar(
            "SELECT id FROM {$this->tableName} WHERE plugin = %s AND option_name = %s AND ref_id = %d",
            [$this->plugin, $key, $refId]
        );

        $data = [
            'option_value' => $serialized,
            'type'         => $type,
            'expires_at'   => $expiresAt,
        ];

        if ($exists) {
            $result = $this->driver->update(
                'illuminate_maze_options',
                $data,
                ['plugin' => $this->plugin, 'option_name' => $key, 'ref_id' => $refId]
            );
        } else {
            $result = $this->driver->insert('illuminate_maze_options', array_merge($data, [
                'plugin'      => $this->plugin,
                'version'     => '1.0.0',
                'option_name' => $key,
                'ref_id'      => $refId,
                'autoload'    => 'no',
            ]));
        }

        if ($refId === 0) {
            $this->forget($key);
        }

        return $result !== false;
    }

    /**
     * Retrieve a ref-scoped value.
     *
     */
    public function getByRef(string $key, int $refId, mixed $default = null): mixed
    {
        if (!$this->tableExists()) {
            return $default;
        }

        $value = $this->driver->selectVar(
            "SELECT option_value FROM {$this->tableName} WHERE plugin = %s AND option_name = %s AND ref_id = %d",
            [$this->plugin, $key, $refId]
        );

        return $value !== null ? $this->maybeUnserialize($value) : $default;
    }

    /**
     * Delete a ref-scoped value.
     *
     */
    public function deleteByRef(string $key, int $refId): bool
    {
        if (!$this->tableExists()) {
            return false;
        }

        if ($refId === 0) {
            $this->forget($key);
        }

        return $this->driver->delete('illuminate_maze_options', [
            'plugin'      => $this->plugin,
            'option_name' => $key,
            'ref_id'      => $refId,
        ]) !== false;
    }

    // ---------------------------------------------------------------
    //  Entity helpers (type = 'entity', single JSON blob, ref_id = 0)
    // ---------------------------------------------------------------

    /**
     * Store a small entity list as one blob (e.g. a plugin's notification channels).
     */
    public function setEntity(string $key, mixed $value): bool
    {
        if (!$this->tableExists()) {
            return false;
        }

        $serialized = $this->encode($value);

        $exists = $this->driver->selectVar(
            "SELECT id FROM {$this->tableName} WHERE plugin = %s AND option_name = %s AND ref_id = 0",
            [$this->plugin, $key]
        );

        $data = [
            'option_value' => $serialized,
            'type'         => 'entity',
            'autoload'     => 'no',
        ];

        if ($exists) {
            $result = $this->driver->update(
                'illuminate_maze_options',
                $data,
                ['plugin' => $this->plugin, 'option_name' => $key, 'ref_id' => 0]
            );
        } else {
            $result = $this->driver->insert('illuminate_maze_options', array_merge($data, [
                'plugin'      => $this->plugin,
                'version'     => '1.0.0',
                'option_name' => $key,
                'ref_id'      => 0,
            ]));
        }

        $this->forget($key);

        return $result !== false;
    }

    // ---------------------------------------------------------------
    //  Query by type
    // ---------------------------------------------------------------

    /**
     * Get all rows matching a type and option_name.
     *
     *
     * @return array<array<string, mixed>>
     */
    public function getByType(string $type, ?string $optionName = null): array
    {
        if (!$this->tableExists()) {
            return [];
        }

        if ($optionName !== null) {
            $rows = $this->driver->select(
                "SELECT * FROM {$this->tableName} WHERE plugin = %s AND type = %s AND option_name = %s ORDER BY ref_id ASC",
                [$this->plugin, $type, $optionName]
            );
        } else {
            $rows = $this->driver->select(
                "SELECT * FROM {$this->tableName} WHERE plugin = %s AND type = %s ORDER BY option_name, ref_id ASC",
                [$this->plugin, $type]
            );
        }

        if (!$rows) {
            return [];
        }

        return array_map(function (array $row): array {
            $row['option_value'] = $this->maybeUnserialize($row['option_value']);
            return $row;
        }, $rows);
    }

    // ---------------------------------------------------------------
    //  Transients (type = 'transient', auto-expiring via expires_at)
    // ---------------------------------------------------------------

    public function setTransient(string $key, mixed $value, int $ttlSeconds): bool
    {
        if (!$this->tableExists()) {
            return false;
        }

        $serialized = $this->encode($value);
        $expiresAt  = gmdate('Y-m-d H:i:s', time() + $ttlSeconds);

        $exists = $this->driver->selectVar(
            "SELECT id FROM {$this->tableName} WHERE plugin = %s AND option_name = %s AND ref_id = 0 AND type = %s",
            [$this->plugin, $key, 'transient']
        );

        $data = [
            'option_value' => $serialized,
            'type'         => 'transient',
            'expires_at'   => $expiresAt,
            'autoload'     => 'no',
        ];

        if ($exists) {
            $result = $this->driver->update(
                'illuminate_maze_options',
                $data,
                ['plugin' => $this->plugin, 'option_name' => $key, 'ref_id' => 0, 'type' => 'transient']
            );
        } else {
            $result = $this->driver->insert('illuminate_maze_options', array_merge($data, [
                'plugin'      => $this->plugin,
                'version'     => '1.0.0',
                'option_name' => $key,
                'ref_id'      => 0,
            ]));
        }

        $this->forget($key);

        // Like TransientStore: one write in PRUNE_LOTTERY sweeps the expired rows nothing reads again.
        if ($result !== false && random_int(1, static::PRUNE_LOTTERY) === 1) {
            $this->deleteExpired();
        }

        return $result !== false;
    }

    public function getTransient(string $key, mixed $default = null): mixed
    {
        if (!$this->tableExists()) {
            return $default;
        }

        $row = $this->driver->select(
            "SELECT option_value, expires_at FROM {$this->tableName} WHERE plugin = %s AND option_name = %s AND ref_id = 0 AND type = %s LIMIT 1",
            [$this->plugin, $key, 'transient']
        );

        if (empty($row)) {
            return $default;
        }

        $row = $row[0];

        if (!empty($row['expires_at']) && strtotime($row['expires_at'] . ' UTC') < time()) {
            $this->driver->delete('illuminate_maze_options', [
                'plugin' => $this->plugin, 'option_name' => $key, 'ref_id' => 0, 'type' => 'transient',
            ]);
            return $default;
        }

        return $this->maybeUnserialize($row['option_value']);
    }

    public function deleteTransient(string $key): bool
    {
        if (!$this->tableExists()) {
            return false;
        }

        $this->forget($key);

        return $this->driver->delete('illuminate_maze_options', [
            'plugin' => $this->plugin, 'option_name' => $key, 'ref_id' => 0, 'type' => 'transient',
        ]) !== false;
    }

    // ---------------------------------------------------------------
    //  Expiry / pruning
    // ---------------------------------------------------------------

    /**
     * Delete all expired rows for this plugin.
     */
    public function deleteExpired(): int
    {
        if (!$this->tableExists()) {
            return 0;
        }

        $this->missing = [];

        $deleted = $this->driver->statement(
            "DELETE FROM {$this->tableName} WHERE plugin = %s AND expires_at IS NOT NULL AND expires_at < %s",
            [$this->plugin, gmdate('Y-m-d H:i:s')]
        );

        return $deleted === false ? 0 : (int) $deleted;
    }

    // ---------------------------------------------------------------
    //  Internals
    // ---------------------------------------------------------------

    /**
     * Drop what this request remembers about a key (its cached value or its absence) after
     * a write that did not go through {@see set()}.
     *
     * @since 0.2.0
     */
    protected function forget(string $key): void
    {
        if ($this->cache !== null) {
            unset($this->cache[$key]);
        }
        unset($this->missing[$key]);
    }

    /**
     * Run a read without WordPress printing its error: a missing table is an expected answer before activation.
     *
     * @since 0.5.0
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    protected function quietly(callable $work): mixed
    {
        if ($this->driver instanceof MySqlConnection) {
            return $this->driver->quietly($work);
        }

        return $work();
    }

    protected function tableExists(): bool
    {
        $this->syncSite();

        if ($this->tableSeen) {
            return true;
        }

        $this->tableSeen = $this->driver->tableExists('illuminate_maze_options');

        return $this->tableSeen;
    }

    /**
     * The stored form of a value: always PHP-serialized, so `false`, `null`, numbers and a string that happens
     * to look serialized all read back exactly. Rows written before 0.2.0 kept plain scalars as they were;
     * {@see maybeUnserialize()} still reads those.
     *
     * @since 0.2.0
     */
    protected function encode(mixed $value): string
    {
        return serialize($value);
    }

    /**
     * Unserialize a stored value when it has the shape of serialized PHP data; a plain
     * scalar is returned as it is (no `unserialize()` call, so no warning to silence).
     *
     * @since 0.2.0 Plain scalars no longer go through `unserialize()`.
     */
    protected function maybeUnserialize(mixed $value): mixed
    {
        if (!is_string($value) || $value === '' || preg_match('/^(?:[adObisN]:|N;)/', $value) !== 1) {
            return $value;
        }

        $unserialized = @unserialize($value, ['allowed_classes' => false]);
        if ($unserialized !== false || $value === 'b:0;') {
            return $unserialized;
        }

        return $value;
    }
}
