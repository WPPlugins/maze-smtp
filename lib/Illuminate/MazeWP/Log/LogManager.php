<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Log;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Support\Arr;

use Illuminate\MazeSmtp\Foundation\Application;
use Illuminate\MazeSmtp\WordPress\Log\Channel;
use Illuminate\MazeSmtp\WordPress\Log\FileWriter;
use Illuminate\MazeSmtp\WordPress\Log\Formatter;
use Illuminate\MazeSmtp\WordPress\Log\LogRoot;

// Laravel 13.x: Illuminate\Log\LogManager
/**
 * A plugin's log channels: which are on, at what level, and how long and how large they may grow.
 *
 * **Nothing is written unless the plugin's `wp-config.php` constant (`MY_PLUGIN_LOG`, see {@see constantName()}) or the
 * `logging.enabled` config switches a channel on**, and then only once the root has passed the protection check. Every
 * limit is a `logging.*` config key of the plugin, so one plugin's settings never reach another's and no global hook is involved. Channel names are lowercase letters, digits, `-` and `_`.
 */
class LogManager
{
    public const DEFAULT_LEVEL = 'warning';
    public const DEFAULT_RETENTION_DAYS = 14;
    public const DEFAULT_MAX_FILE_SIZE = 5 * 1024 * 1024;
    public const DEFAULT_MAX_ROTATIONS = 5;
    public const DEFAULT_MAX_TOTAL_SIZE = 50 * 1024 * 1024;
    public const MAX_ROTATIONS_LIMIT = 100;

    /**
     * settings resolver: `(key, default, ...args)`, see {@see configResolver()}.
     *
     * @var \Closure(string, mixed, mixed...): mixed
     */
    protected \Closure $filter;

    /**
     * @var \Closure(): int
     */
    protected \Closure $clock;

    protected FileWriter $writer;

    /**
     * @var array<string, Channel>
     */
    protected array $channels = [];

    /** @var array<string, true> */
    protected array $knownChannels = [];

    protected function limitedChannel(string $channel): string
    {
        $channel = self::normalise($channel);
        if (!isset($this->knownChannels[$channel]) && count($this->knownChannels) >= 64) {
            return 'overflow';
        }
        $this->knownChannels[$channel] = true;
        return $channel;
    }

    /**
     * Subdirectories of the root whose matching files the manager may prune: name => regex.
     *
     * @var array<string, string>
     */
    protected array $managed = [];

    /**
     * @param string                              $slug     The plugin's slug.
     * @param LogRoot                             $root     Where the files go.
     * @param (callable(string, mixed, mixed...): mixed)|null $filter Returns the default by default.
     * @param (callable(): int)|null              $clock    `time()` by default.
     * @param (callable(string): mixed)|null      $errorLog `error_log()` by default.
     */
    public function __construct(
        protected string $slug,
        protected LogRoot $root,
        ?callable $filter = null,
        ?callable $clock = null,
        ?callable $errorLog = null,
    ) {
        $this->filter = $filter !== null
            ? \Closure::fromCallable($filter)
            : static fn (string $key, mixed $value, mixed ...$args): mixed => $value;
        if (\defined(self::constantFor($slug) . '_TRUST_ROOT') && \constant(self::constantFor($slug) . '_TRUST_ROOT') === true) {
            $root->assumeProtected();
        }
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : static fn (): int => time();
        $errorLog = $errorLog !== null
            ? \Closure::fromCallable($errorLog)
            : static function (string $message): void {
                error_log($message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a log write failed; PHP's own log is the only place left to say so.
            };
        $this->writer = new FileWriter($root, $this, $this->clock, static function (string $message) use ($errorLog): void {
            $errorLog($message);
        });
    }

    /**
     * The manager for an application: its slug, the WordPress root (or `storage/logs`).
     */
    public static function fromApplication(Application $app): self
    {
        $filter = self::configResolver($app);
        $slug = $app->pluginSlug();

        return new self($slug, LogRoot::resolve($slug, $app->storagePath('logs'), $filter), $filter);
    }

    // Maze-native: settings come from the plugin's own `logging` config, never from global WordPress filters
    /**
     * Resolve a setting from the plugin's config: `logging.<setting>`. A scalar applies to every channel; an
     * array keyed by channel name (with `*` as the fallback) sets it per channel; `logging.enabled` may also be
     * a list of channel names; `logging.context` is a callable `fn (array $context, string $channel, string $slug): array`.
     * A missing key leaves the default.
     *
     * @return \Closure(string, mixed, mixed...): mixed
     */
    public static function configResolver(Application $app): \Closure
    {
        return static function (string $key, mixed $default, mixed ...$args) use ($app): mixed {
            try {
                $value = $app->make('config')->get($key);
            } catch (\Throwable) {
                return $default;
            }
            if ($value === null) {
                return $default;
            }
            if ($key === 'logging.context') {
                return is_callable($value) ? $value($default, ...$args) : $default;
            }
            $channel = count($args) >= 2 && is_string($args[0]) ? $args[0] : null;
            if (is_array($value)) {
                if (Arr::isList($value)) {
                    return $channel !== null && in_array($channel, $value, true);
                }

                return ($channel !== null && array_key_exists($channel, $value)) ? $value[$channel] : ($value['*'] ?? $default);
            }

            return $value;
        };
    }

    /**
     * A channel's logger.
     */
    public function channel(string $name): Channel
    {
        $name = $this->limitedChannel($name);

        return $this->channels[$name] ??= new Channel($this, $name);
    }

    /**
     * Let the manager prune a subdirectory of the root that another writer fills (a plugin's
     * debug-session files, say): files whose names match `$pattern` count toward the size ceiling
     * and are deleted oldest-first with the channel files. Nothing else in the root is ever touched.
     *
     * @param string $subdirectory A direct child of the root, for example `debug-sessions`.
     * @param string $pattern      A PCRE the file names match.
     */
    public function manage(string $subdirectory, string $pattern): static
    {
        $subdirectory = trim($subdirectory, '/\\');
        if ($subdirectory !== '' && !str_contains($subdirectory, '..') && @preg_match($pattern, '') !== false) {
            $this->managed[$subdirectory] = $pattern;
        }

        return $this;
    }

    /**
     * The subdirectories registered with {@see manage()}.
     *
     * @return array<string, string>
     */
    public function managedDirectories(): array
    {
        return $this->managed;
    }

    /**
     * The plugin's slug.
     */
    public function slug(): string
    {
        return $this->slug;
    }

    /**
     * The log root.
     */
    public function root(): LogRoot
    {
        return $this->root;
    }

    // Differs from Laravel: every channel is off until the plugin's constant or config switches it on; Laravel logs by default
    /**
     * Whether a channel writes at all. Off unless the plugin's constant or `logging.enabled` config says otherwise.
     */
    public function enabled(string $channel): bool
    {
        // Config `logging.*`: whether a log channel writes to disk. Every channel is off by default.
        $channel = self::normalise($channel);

        return $this->root->isProtected() && (bool) $this->apply('logging.enabled', $this->enabledByConstant($channel), $channel, $this->slug);
    }

    /**
     * The `wp-config.php` constant that switches this plugin's logging on: the slug upper-cased with
     * every non-alphanumeric run turned into `_`, plus `_LOG` (`my-plugin` → `MY_PLUGIN_LOG`).
     */
    public function constantName(): string
    {
        return self::constantFor($this->slug);
    }

    /**
     * {@see constantName()} for a slug, without a manager.
     */
    public static function constantFor(string $slug): string
    {
        return strtoupper(trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', $slug), '_')) . '_LOG';
    }

    // Maze-native: a per-plugin switch in wp-config.php so logging can be turned on without code or config
    /**
     * The channels the plugin's constant switches on: `true`, `'all'` or `'*'` for every channel, a
     * comma-separated string or an array for those named, `[]` when it is undefined, false or empty.
     *
     * @return list<string>|true `true` means every channel
     */
    public function configuredChannels(): array|bool
    {
        $name = $this->constantName();
        if (!\defined($name)) {
            return [];
        }
        $value = \constant($name);
        if ($value === true || (is_string($value) && in_array(strtolower(trim($value)), ['all', '*', '1', 'true'], true))) {
            return true;
        }
        if (is_string($value)) {
            $value = explode(',', $value);
        }
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(static fn (mixed $c): string => is_string($c) ? self::normalise(trim($c)) : '', $value), static fn (string $c): bool => $c !== ''));
    }

    /**
     * The `wp-config.php` constant (`<constantName()>_TRUST_ROOT`, for example `MY_PLUGIN_LOG_TRUST_ROOT`) with which
     * the site owner vouches that the server already denies web access to the log folder, for a site that cannot
     * probe itself. Only the value `true` counts.
     */
    public function trustConstantName(): string
    {
        return $this->constantName() . '_TRUST_ROOT';
    }

    /**
     * Why file logging is not writing although the plugin's constant asks for it, or null when nothing is wrong
     * (not configured, protected, trusted or the first check has not run yet).
     */
    public function problem(): ?string
    {
        if (!$this->configured()) {
            return null;
        }
        $status = $this->root->protectionStatus();

        return $status['state'] === 'failed' ? $status['reason'] : null;
    }

    /**
     * Whether the plugin's constant asks for any file logging at all.
     */
    public function configured(): bool
    {
        return $this->configuredChannels() !== [];
    }

    protected function enabledByConstant(string $channel): bool
    {
        $channels = $this->configuredChannels();

        return $channels === true || in_array($channel, $channels, true);
    }

    /**
     * The daily upkeep of file logging: re-check the root's protection when its receipt has lapsed,
     * then prune. Runs from the plugin's own WP-Cron event when the constant is set; a plugin that
     * switches channels on only with config calls it from its own daily job. It is the only
     * place that makes a network request, never the write path.
     */
    public function maintain(): void
    {
        try {
            if (!$this->root->hasReceipt()) {
                $this->root->verifyProtection();
            }
            $this->prune();
        } catch (\Throwable) {
            // intentionally silent: upkeep never breaks the request that triggered it.
        }
    }

    /**
     * The least severe PSR-3 level a channel writes.
     */
    public function level(string $channel): string
    {
        // Config `logging.*`: the least severe level a log channel writes.
        $level = strtolower((string) $this->apply('logging.level', self::DEFAULT_LEVEL, $channel, $this->slug));

        return \in_array($level, Formatter::LEVELS, true) ? $level : self::DEFAULT_LEVEL;
    }

    /**
     * Days a channel's files are kept (at least 1).
     */
    public function retentionDays(string $channel): int
    {
        // Config `logging.*`: how many days of a log channel's files are kept.
        return max(1, (int) $this->apply('logging.retention_days', self::DEFAULT_RETENTION_DAYS, $channel, $this->slug));
    }

    /**
     * Bytes after which a channel's file rotates (at least 1 KB).
     */
    public function maxFileSize(string $channel): int
    {
        // Config `logging.*`: the size at which a log channel's file rotates to the next one.
        return max(1024, (int) $this->apply('logging.max_file_size', self::DEFAULT_MAX_FILE_SIZE, $channel, $this->slug));
    }

    /**
     * Rotations a channel keeps per day before reusing the oldest (at least 1).
     */
    public function maxRotations(string $channel): int
    {
        // Config `logging.*`: how many size rotations a log channel keeps per day before it reuses the oldest.
        return max(1, min(self::MAX_ROTATIONS_LIMIT, (int) $this->apply('logging.max_rotations', self::DEFAULT_MAX_ROTATIONS, $channel, $this->slug)));
    }

    /**
     * The ceiling for everything under the log root (at least 64 KB).
     */
    public function maxTotalSize(): int
    {
        // Config `logging.*`: the most the whole log directory may hold; the oldest files go first.
        return max(65536, (int) $this->apply('logging.max_total_size', self::DEFAULT_MAX_TOTAL_SIZE, $this->slug));
    }

    /**
     * Write one entry to a channel, if it is on and the level passes.
     *
     * @param array<mixed> $context
     */
    public function write(string $channel, string $level, string $message, array $context = []): void
    {
        try {
            $channel = $this->limitedChannel($channel);
            if (!$this->enabled($channel) || !Formatter::passes($level, $this->level($channel))) {
                return;
            }

            $context = Formatter::redact($context);
            // Config `logging.*`: a log entry's context after the default masking, before it is written.
            $context = Formatter::redact((array) $this->apply('logging.context', $context, $channel, $this->slug));

            $this->writer->append($channel, Formatter::line($level, $message, $context, ($this->clock)()));
        } catch (\Throwable) {
            // intentionally silent: logging never breaks the code that logs.
        }
    }

    /**
     * Append a preformatted block to a channel, if it is on — for developer channels that write
     * multi-line diagnostics. The block is written as given; the level filter does not apply.
     */
    public function append(string $channel, string $block): void
    {
        try {
            $channel = $this->limitedChannel($channel);
            if (!$this->enabled($channel)) {
                return;
            }
            $block = Formatter::scrub($block);
            if (!str_ends_with($block, "\n")) {
                $block .= "\n";
            }

            $this->writer->append($channel, $block);
        } catch (\Throwable) {
            // intentionally silent: logging never breaks the code that logs.
        }
    }

    /**
     * Apply retention and the size ceiling now.
     *
     * @return int Files removed.
     */
    public function prune(): int
    {
        try {
            return $this->writer->prune();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Resolve a setting through the injected callable.
     */
    protected function apply(string $tag, mixed $value, mixed ...$args): mixed
    {
        return ($this->filter)($tag, $value, ...$args);
    }

    /**
     * A safe channel name: lowercase letters, digits, `-` and `_`.
     */
    public static function normalise(string $channel): string
    {
        $channel = strtolower((string) preg_replace('/[^a-z0-9_-]+/i', '-', $channel));
        $channel = trim($channel, '-');

        if (strlen($channel) > 64) {
            $channel = substr($channel, 0, 47) . '-' . substr(hash('sha256', $channel), 0, 16);
        }
        return $channel !== '' ? $channel : 'app';
    }
}
