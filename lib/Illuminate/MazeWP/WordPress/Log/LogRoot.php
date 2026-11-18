<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Log;

defined('ABSPATH') || exit;

// Maze-native: log location under WordPress uploads, protected from the web
/**
 * Where a plugin's log files live, how they are named, and what protects them.
 *
 * On WordPress the root is `<uploads>/illuminate-maze/<slug>/logs`: the one location WordPress
 * guarantees writable, that survives plugin updates, and that follows multisite's per-site
 * uploads. Elsewhere (the framework's own suite, a non-WordPress host) it is the application's
 * `storage/logs`. The plugin's `logging.path` config moves it.
 *
 * File names carry a keyed hash — `<channel>[.<n>]-<Y-m-d>-<hash>.log` — because a web server
 * that ignores `.htaccess` (nginx) will serve any file whose name is known; without the site's
 * salt nobody can compute the name.
 */
class LogRoot
{
    /**
     * Files that protect the root and are never pruned.
     */
    public const PROTECTION_FILES = ['.htaccess', 'index.php', 'web.config'];

    /**
     * Channel file names: channel, optional rotation, date, hash.
     */
    public const FILE_PATTERN = '/^(?<channel>[a-z0-9_-]+)(?:\.(?<n>\d+))?-(?<date>\d{4}-\d{2}-\d{2})-(?<hash>[0-9a-f]{10})\.log$/';

    protected bool $trusted = false;

    public function __construct(
        protected string $path,
        protected string $slug,
        protected string $salt,
        protected ?string $url = null,
        protected bool $requiresVerification = true,
    ) {
        $this->path = rtrim($path, '/\\');
    }

    /**
     * Resolve the root for a plugin.
     *
     * @param string   $slug     The plugin's slug.
     * @param string   $fallback Directory used when WordPress's uploads directory is unavailable.
     * @param callable $filter   settings resolver, see {@see \Illuminate\MazeSmtp\Log\LogManager::configResolver()}.
     */
    public static function resolve(string $slug, string $fallback, callable $filter): self
    {
        $path = $fallback;

        if (\function_exists('wp_upload_dir')) {
            $uploads = \wp_upload_dir(null, false);
            $base = \is_array($uploads) ? (string) ($uploads['basedir'] ?? '') : '';
            if ($base !== '') {
                $path = rtrim($base, '/\\') . '/illuminate-maze/' . $slug . '/logs';
            }
        }

        // Config `logging.*`: the directory a plugin's log files are written to.
        $path = (string) $filter('logging.path', $path, $slug);

        $url = null;
        if (isset($base, $uploads) && $base !== '' && str_starts_with($path, rtrim($base, '/\\') . '/')) {
            $url = rtrim((string) ($uploads['baseurl'] ?? ''), '/') . substr($path, strlen(rtrim($base, '/\\')));
        }
        // A root outside the WordPress directory tree cannot be served by the web server, so it needs no probe;
        // one inside it (uploads, or elsewhere under ABSPATH) must pass verifyProtection() before it is written.
        $reachable = $url !== null || (\defined('ABSPATH') && str_starts_with($path . '/', rtrim(str_replace('\\', '/', (string) \constant('ABSPATH')), '/') . '/'));

        return new self($path, $slug, self::salt($path), $url, function_exists('wp_upload_dir') && $reachable);
    }

    /**
     * The key file names are hashed with: the site's `AUTH_SALT`, WordPress's auth salt, or —
     * outside WordPress — a value derived from the path.
     */
    protected static function salt(string $path): string
    {
        // WordPress's sample configuration ships this phrase; a site that kept it has no secret.
        $placeholder = 'put your unique phrase here';
        if (\defined('AUTH_SALT') && \is_string(\constant('AUTH_SALT')) && \constant('AUTH_SALT') !== '' && \constant('AUTH_SALT') !== $placeholder) {
            return (string) \constant('AUTH_SALT');
        }
        if (\function_exists('wp_salt')) {
            // Generates and stores a random salt when the constant is missing or the placeholder.
            return (string) \wp_salt('auth');
        }

        return hash('sha256', __FILE__ . '|' . $path);
    }

    /**
     * The root directory, without a trailing slash.
     */
    public function path(string $relative = ''): string
    {
        return $this->path . ($relative !== '' ? '/' . ltrim($relative, '/') : '');
    }

    /**
     * The file name of a channel's log for a day and a rotation number (0 = the first file).
     */
    public function fileName(string $channel, string $date, int $rotation = 0): string
    {
        $hash = substr(hash_hmac('sha256', "{$this->slug}|{$channel}|{$date}|{$rotation}", $this->salt), 0, 10);

        return $channel . ($rotation > 0 ? '.' . $rotation : '') . '-' . $date . '-' . $hash . '.log';
    }

    /**
     * Parse a channel file name.
     *
     * @return array{channel: string, rotation: int, date: string}|null Null for any other file.
     */
    public function parse(string $fileName): ?array
    {
        if (!preg_match(self::FILE_PATTERN, $fileName, $m)) {
            return null;
        }

        return ['channel' => $m['channel'], 'rotation' => (int) $m['n'], 'date' => $m['date']];
    }

    /**
     * Create the root and its protection files when missing.
     *
     * Protection files go only into a directory this method created, or one that already carries
     * them (recognised by the signature line): a root moved onto an existing shared folder —
     * `wp-content`, say — must never receive a deny-all `.htaccess` that would lock the site's
     * assets away on Apache.
     *
     * @return bool Whether the root exists and is writable.
     */
    public function ensure(): bool
    {
        if ($this->path === '' || str_contains(str_replace('\\', '/', $this->path), '/../')) {
            return false;
        }
        for ($part = $this->path; $part !== dirname($part); $part = dirname($part)) {
            if (is_link($part)) {
                return false;
            }
        }

        $created = false;
        if (!is_dir($this->path)) {
            $created = \function_exists('wp_mkdir_p')
                ? \wp_mkdir_p($this->path)
                : @mkdir($this->path, 0750, true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- outside WordPress only.
            if (!$created && !is_dir($this->path)) {
                return false;
            }
            @chmod($this->path, 0750); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- the log root is not group- or world-writable.
            $created = true;
        }

        if (!is_writable($this->path)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- direct filesystem check on the log root.
            return false;
        }

        if (!$created && !$this->isOwnRoot()) {
            return true;
        }

        foreach (self::protectionFiles() as $name => $contents) {
            $file = $this->path . '/' . $name;
            if (is_link($file)) {
                return false;
            }
            if (!is_file($file) && @file_put_contents($file, $contents) === false) {
                return false;
            }
        }

        return true;
    }

    /** File writes require a recent successful HTTP denial check in WordPress. */
    public function isProtected(): bool
    {
        return !$this->requiresVerification || $this->trusted || (function_exists('get_transient') && get_transient($this->verificationKey()) === 'denied');
    }

    // Maze-native: the site owner vouches for a root the loopback probe cannot test (staging behind basic auth, loopback blocked)
    /**
     * Accept this root as web-protected without a probe. Only `wp-config.php` should cause this: the owner has
     * installed the server rule (nginx `location … { deny all; }`, Apache `.htaccess` honoured) and takes the
     * responsibility the receipt otherwise carries.
     */
    public function assumeProtected(): void
    {
        $this->trusted = true;
    }

    /**
     * Where protection stands, and why when it fails — for a notice or a CLI line, never the write path.
     *
     * @return array{state: 'not-required'|'trusted'|'ok'|'pending'|'failed', reason: string}
     */
    public function protectionStatus(): array
    {
        if (!$this->requiresVerification) {
            return ['state' => 'not-required', 'reason' => ''];
        }
        if ($this->trusted) {
            return ['state' => 'trusted', 'reason' => ''];
        }
        $receipt = function_exists('get_transient') ? get_transient($this->verificationKey()) : false;
        if ($receipt === 'denied') {
            return ['state' => 'ok', 'reason' => ''];
        }
        if (is_string($receipt) && str_starts_with($receipt, 'unverified')) {
            return ['state' => 'failed', 'reason' => (string) substr($receipt, 11)];
        }

        return ['state' => 'pending', 'reason' => ''];
    }

    /**
     * Whether a verification result (passed or failed) is still on record, so callers do not probe again.
     */
    public function hasReceipt(): bool
    {
        return !$this->requiresVerification || $this->trusted || (function_exists('get_transient') && get_transient($this->verificationKey()) !== false);
    }

    protected function verificationKey(): string
    {
        return 'maze_log_protection_' . substr(hash('sha256', $this->path . '|' . $this->url), 0, 32);
    }

    /**
     * Run explicitly from an admin health check or CLI, never from the write hot path.
     * A successful receipt expires after one day; recheck after server/URL changes.
     */
    public function verifyProtection(): bool
    {
        if (!$this->requiresVerification || $this->trusted) {
            return true;
        }
        $reason = 'the log folder is not under the uploads directory, so its URL is unknown and it cannot be probed';
        $denied = false;
        if ($this->url !== null && $this->url !== '' && function_exists('wp_remote_get')) {
            $reason = 'the log folder could not be created or written';
            if ($this->ensure()) {
                $file = $this->fileName('probe-' . bin2hex(random_bytes(8)), gmdate('Y-m-d'));
                $path = $this->path($file);
                $reason = 'the probe file could not be written';
                try {
                    if (file_put_contents($path, 'Harmless Illuminate Maze log protection probe.', LOCK_EX) !== false) {
                        $requestUrl = $this->url . '/' . rawurlencode($file) . '?maze_probe=' . bin2hex(random_bytes(8));
                        $args = ['timeout' => 5, 'redirection' => 0, 'headers' => ['Cache-Control' => 'no-cache']];
                        $response = wp_remote_get($requestUrl, $args);
                        // Follow only an exact same-host/path/query upgrade to HTTPS, never an arbitrary redirect.
                        $secureUrl = str_starts_with($requestUrl, 'http://') ? 'https://' . substr($requestUrl, 7) : null;
                        if ($secureUrl !== null && !is_wp_error($response)
                            && in_array((int) wp_remote_retrieve_response_code($response), [301, 302, 307, 308], true)
                            && wp_remote_retrieve_header($response, 'location') === $secureUrl) {
                            $response = wp_remote_get($secureUrl, $args);
                        }
                        if (is_wp_error($response)) {
                            $reason = 'the site could not request its own uploads URL (' . substr(Formatter::escape($response->get_error_message()), 0, 160) . '): loopback requests are blocked or the host needs credentials';
                        } else {
                            $code = (int) wp_remote_retrieve_response_code($response);
                            $denied = in_array($code, [403, 404], true);
                            $reason = $code === 200
                                ? 'log files are publicly readable (HTTP 200): the web server serves this folder'
                                : 'the probe answered HTTP ' . $code . ', not 403 or 404';
                        }
                    }
                } finally {
                    if (is_file($path) && !is_link($path)) {
                        if (function_exists('wp_delete_file')) {
                            wp_delete_file($path);
                        } else {
                            @unlink($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- standalone log checks outside WordPress only.
                        }
                    }
                }
            }
        }
        if (function_exists('set_transient')) {
            set_transient($this->verificationKey(), $denied ? 'denied' : 'unverified:' . $reason, $denied ? 86400 : 3600);
        }
        return $denied;
    }

    /**
     * Whether the directory already carries this framework's protection files.
     */
    public function isOwnRoot(): bool
    {
        // Only the .htaccess carries a signature no other software writes; a stock index.php does not.
        $file = $this->path . '/.htaccess';

        return is_file($file) && (string) @file_get_contents($file) === self::protectionFiles()['.htaccess']; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local signature check.
    }

    /**
     * The protection files and their contents.
     *
     * @return array<string, string>
     */
    public static function protectionFiles(): array
    {
        return [
            '.htaccess' => "# Written by Illuminate Maze: log files are not served.\n"
                . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n",
            'index.php' => "<?php\n// Illuminate Maze log directory: nothing is served from here.\n",
            'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n"
                . "    <authorization>\n      <deny users=\"*\" />\n    </authorization>\n  </system.webServer>\n</configuration>\n",
        ];
    }
}
