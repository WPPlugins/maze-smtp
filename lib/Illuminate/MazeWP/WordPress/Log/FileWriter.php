<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Log;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Log\LogManager;

// Maze-native: bounded file writing; Laravel delegates to Monolog handlers
/**
 * Appends to channel files and keeps the log root bounded.
 *
 * - One file per channel per UTC day. When the day's file would pass the size limit the channel
 *   moves to `.1`, `.2` … up to the rotation limit, then wraps around and reuses (truncates) the
 *   oldest rotation of the day, so the newest entries are always kept and a single day can never
 *   exceed `(rotations + 1) × size`.
 * - Every time a channel starts a new file (a new day or a rotation) the whole root is pruned:
 *   files past their channel's retention, then the oldest files until the root is under its size
 *   ceiling. This needs no scheduler; a daily job may call {@see prune()} as well.
 * - Appends hold an exclusive lock. A write that fails is reported once through `error_log()` and
 *   the channel stops writing for the rest of the request, so a full disk costs one line per
 *   request, not one per entry.
 */
class FileWriter
{
    /**
     * Mode for new log files: owner read/write, group read, nothing for others.
     */
    public const FILE_MODE = 0640;

    /**
     * Per-channel state for this request: the day and the current rotation.
     *
     * @var array<string, array{date: string, rotation: int}>
     */
    protected array $state = [];

    /**
     * Channels that failed to write in this request.
     *
     * @var array<string, int>
     */
    protected array $failed = [];

    /**
     * @param \Closure(): int                  $clock    Current Unix time.
     * @param \Closure(string): void           $errorLog Where failures are reported.
     */
    public function __construct(
        protected LogRoot $root,
        protected LogManager $manager,
        protected \Closure $clock,
        protected \Closure $errorLog,
    ) {
    }

    /**
     * Append text (one or more complete lines) to a channel's current file.
     */
    public function append(string $channel, string $text): void
    {
        if (($this->failed[$channel] ?? 0) > ($this->clock)() || $text === '') {
            return;
        }
        if (!$this->root->ensure() || !$this->root->isProtected()) {
            $this->fail($channel, 'log directory is unwritable or HTTP protection has not been verified');
            return;
        }
        $this->locked(function () use ($channel, $text): void {
            $this->appendLocked($channel, $text);
        });
    }

    protected function appendLocked(string $channel, string $text): void
    {
        $date = gmdate('Y-m-d', ($this->clock)());
        $rotation = ($this->state[$channel]['date'] ?? null) === $date
            ? $this->state[$channel]['rotation']
            : $this->current($channel, $date);

        $maxSize = min($this->manager->maxFileSize($channel), $this->manager->maxTotalSize());
        $recordLimit = min($maxSize, 65536);
        if (strlen($text) > $recordLimit) {
            $suffix = " [truncated]\n";
            $text = substr($text, 0, $recordLimit - strlen($suffix)) . $suffix;
        }
        $maxRotations = $this->manager->maxRotations($channel);
        $rotation = min($rotation, $maxRotations);

        // The size that decides a rotation is read under the lock, so another process's writes count.
        $path = $this->root->path($this->root->fileName($channel, $date, $rotation));
        $result = $this->write($path, $text, $maxSize, false);

        if ($result === 'full') {
            $rotation = ($rotation + 1) % ($maxRotations + 1);
            $path = $this->root->path($this->root->fileName($channel, $date, $rotation));
            // A full file in the next slot is a stale rotation (reused, truncated); a partly filled one
            // was just started by another process and is appended to.
            $result = $this->write($path, $text, $maxSize, true);
        }

        if ($result === 'failed') {
            $this->fail($channel, 'cannot write ' . $path);
            return;
        }

        $this->state[$channel] = ['date' => $date, 'rotation' => $rotation];

        $this->pruneLocked();
    }

    /**
     * Delete files past their channel's retention, then the oldest files until the root is under
     * its size ceiling. Protection files are never touched.
     *
     * @return int Files removed.
     */
    public function prune(): int
    {
        if (!$this->root->ensure()) {
            return 0;
        }
        return (int) $this->locked(fn (): int => $this->pruneLocked());
    }

    /** Selection, truncation, append and pruning share the same lock across PHP processes. */
    protected function locked(\Closure $work): mixed
    {
        $path = $this->root->path('.maze-log.lock');
        if (is_link($path)) {
            return null;
        }
        $handle = @fopen($path, 'c+b'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the shared log lock requires a local stream for flock() and ftruncate(); WP_Filesystem exposes no stream handle.
        if ($handle === false) {
            return null;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return null;
            }
            $data = stream_get_contents($handle, 65536);
            $state = is_string($data) ? json_decode($data, true) : null;
            $this->state = is_array($state) ? array_slice($state, -65, null, true) : [];
            try {
                return $work();
            } finally {
                $json = json_encode(array_slice($this->state, -65, null, true), JSON_THROW_ON_ERROR);
                rewind($handle);
                if (!ftruncate($handle, 0) || fwrite($handle, $json) !== strlen($json) || !fflush($handle)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- replace the rotation state while holding the native log-root lock.
                    $this->state = [];
                }
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- release the native stream used for the log-root lock.
        }
    }

    protected function pruneLocked(): int
    {
        $dir = $this->root->path();
        if (!is_dir($dir)) {
            return 0;
        }

        $now = ($this->clock)();
        $removed = 0;
        $files = [];

        foreach ($this->files($dir) as $path) {
            $parsed = $this->root->parse(basename($path));
            if ($parsed !== null && \dirname($path) === $dir) {
                $days = $this->manager->retentionDays($parsed['channel']);
                $cutoff = gmdate('Y-m-d', $now - ($days - 1) * 86400);
                if ($parsed['date'] < $cutoff && $this->delete($path)) {
                    $removed++;
                    continue;
                }
            }
            $files[$path] = [(int) @filemtime($path), (int) @filesize($path)];
        }

        $total = array_sum(array_column($files, 1));
        $ceiling = $this->manager->maxTotalSize();
        $remainingFiles = count($files);
        if ($total > $ceiling || $remainingFiles > 1024) {
            uasort($files, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
            foreach ($files as $path => [, $size]) {
                if ($total <= $ceiling && $remainingFiles <= 1024) {
                    break;
                }
                if ($this->delete($path)) {
                    $total -= $size;
                    $remainingFiles--;
                    $removed++;
                }
            }
        }

        if ($removed > 0) {
            clearstatcache();
            $this->state = [];
        }

        return $removed;
    }

    /**
     * The rotation to continue today: the most recently written one. File times have a resolution
     * of one second, so on a tie the less full file wins — in a ring every file but the current one
     * has been filled to the limit.
     */
    protected function current(string $channel, string $date): int
    {
        $best = 0;
        $bestKey = null;

        for ($n = 0; $n <= $this->manager->maxRotations($channel); $n++) {
            $path = $this->root->path($this->root->fileName($channel, $date, $n));
            if (!is_file($path)) {
                continue;
            }
            clearstatcache(true, $path);
            $key = [(int) @filemtime($path), -(int) @filesize($path)];
            if ($bestKey === null || $key > $bestKey) {
                $bestKey = $key;
                $best = $n;
            }
        }

        return $best;
    }

    /**
     * Append under an exclusive lock.
     *
     * Returns `full` (nothing written: the file would pass the size limit), `new` (written, the
     * file is new or was reused), `appended`, or `failed`. With `$mayReuse`, a file that is full
     * is truncated and reused instead of reported full.
     */
    protected function write(string $path, string $text, int $maxSize, bool $mayReuse): string
    {
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            return 'failed';
        }
        $existed = is_file($path);
        // phpcs:disable WordPress.WP.AlternativeFunctions -- WP_Filesystem has no locked append and may be FTP-backed; log writes go straight to the local disk.
        $handle = @fopen($path, 'cb');
        if ($handle === false) {
            return 'failed';
        }

        clearstatcache(true, $path);
        $pathStat = @lstat($path);
        $opened = fstat($handle);
        if ($pathStat === false || $opened === false || ($pathStat['mode'] & 0170000) !== 0100000 || $pathStat['ino'] !== $opened['ino'] || $pathStat['dev'] !== $opened['dev']) {
            fclose($handle);
            return 'failed';
        }

        $result = 'failed';
        if (flock($handle, LOCK_EX)) {
            $stat = fstat($handle);
            $size = \is_array($stat) ? (int) $stat['size'] : 0;
            $reused = false;

            if ($size > 0 && $size + \strlen($text) > $maxSize) {
                if ($mayReuse) {
                    if (!ftruncate($handle, 0)) {
                        flock($handle, LOCK_UN);
                        fclose($handle);
                        return 'failed';
                    }
                    $size = 0;
                    $reused = true;
                } else {
                    $result = 'full';
                }
            }

            if ($result !== 'full') {
                fseek($handle, $size);
                $written = fwrite($handle, $text) === \strlen($text) && fflush($handle);
                $result = !$written ? 'failed' : (($reused || !$existed || $size === 0) ? 'new' : 'appended');
            }
            flock($handle, LOCK_UN);
        }
        fclose($handle);
        // phpcs:enable

        if (!$existed) {
            @chmod($path, self::FILE_MODE); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- log files are not group-writable or world-readable.
        }

        return $result;
    }

    /**
     * The files the manager owns: channel files in the root, and files in a subdirectory the
     * plugin registered with {@see LogManager::manage()} whose names match its pattern. Anything
     * else in the directory — a root that was pointed at a shared folder, a file a person left
     * there — is never counted or deleted.
     *
     * @return list<string>
     */
    protected function files(string $dir): array
    {
        $out = [];
        foreach ((array) @scandir($dir) as $name) {
            if (!\is_string($name) || $this->root->parse($name) === null) {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_file($path) && !is_link($path)) {
                $out[] = $path;
            }
        }

        foreach ($this->manager->managedDirectories() as $subdir => $pattern) {
            $sub = $dir . '/' . $subdir;
            if (!is_dir($sub) || is_link($sub)) {
                continue;
            }
            foreach ((array) @scandir($sub) as $name) {
                if (\is_string($name) && preg_match($pattern, $name) && is_file($sub . '/' . $name) && !is_link($sub . '/' . $name)) {
                    $out[] = $sub . '/' . $name;
                }
            }
        }

        return $out;
    }

    /**
     * Delete a file; another process removing it first is not an error.
     */
    protected function delete(string $path): bool
    {
        if (\function_exists('wp_delete_file')) {
            \wp_delete_file($path);
        } else {
            @unlink($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- outside WordPress only.
        }

        return !is_file($path);
    }

    /**
     * Report a failed write once and stop the channel for this request.
     */
    protected function fail(string $channel, string $reason): void
    {
        if (count($this->failed) >= 65) {
            $this->failed = [];
        }
        $this->failed[$channel] = ($this->clock)() + 60;
        ($this->errorLog)('[illuminate-maze-log] ' . $channel . ': ' . $reason);
    }
}
