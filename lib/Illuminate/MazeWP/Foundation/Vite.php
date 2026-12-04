<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Foundation;

defined('ABSPATH') || exit;

use Exception;
use InvalidArgumentException;

// Laravel 13.x: Illuminate\Foundation\Vite
/**
 * Resolves Vite development-server and production-manifest assets for WordPress.
 *
 * The development server is never started by PHP. When the configured hot file exists,
 * this service points the browser at the running Vite server; otherwise it uses the build
 * manifest and the plugin's public asset URL.
 */
class Vite
{
    /**
     * The manifest file path.
     */
    protected string $manifestPath;

    /**
     * The public URL prefix for built assets.
     */
    protected string $baseUrl;

    /**
     * The optional Vite hot-file path written by the frontend dev-server plugin.
     */
    protected ?string $hotFilePath;

    /**
     * Null reads the hot file, false forces production, and a string forces the given server.
     *
     * @var string|false|null
     */
    protected string|false|null $configuredDevServerUrl;

    /**
     * Whether the React Fast Refresh preamble should be printed in development.
     */
    protected bool $reactRefresh;

    /**
     * Plugin-specific prefix for the shared Vite client script handle.
     */
    protected string $clientHandlePrefix;

    /**
     * The loaded manifest data.
     *
     * @var array<string, mixed>
     */
    protected array $manifest = [];

    protected bool $loaded = false;

    /** @var array<string, bool> */
    protected static array $moduleTagFilters = [];

    /** @var array<string, bool> */
    protected static array $reactRefreshHooks = [];

    /**
     * Build a plugin-scoped Vite service from application paths and `assets.vite` configuration.
     *
     * @param mixed $configuration Plugin's `assets.vite` configuration.
     */
    public static function forPlugin(
        string $pluginPath,
        string $pluginUrl,
        string $pluginSlug,
        mixed $configuration = []
    ): self {
        if (!is_array($configuration)) {
            throw new InvalidArgumentException('The assets.vite configuration must be an array.');
        }

        $manifest = static::relativePath($configuration['manifest'] ?? 'manifest.json', 'assets.vite.manifest');
        $configuredBuildDirectory = $configuration['build_directory'] ?? null;

        if ($configuredBuildDirectory !== null && $configuredBuildDirectory !== '') {
            if (!is_string($configuredBuildDirectory)) {
                throw new InvalidArgumentException('The assets.vite.build_directory configuration must be a relative path.');
            }
            $buildDirectory = static::relativePath($configuredBuildDirectory, 'assets.vite.build_directory');
        } else {
            $buildDirectory = static::discoverBuildDirectory($pluginPath, $manifest);
        }

        $configuredHotFile = $configuration['hot_file'] ?? 'public/hot';
        $hotFilePath = $configuredHotFile === false
            ? null
            : rtrim($pluginPath, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, static::relativePath($configuredHotFile, 'assets.vite.hot_file'));

        $devServerUrl = $configuration['dev_server_url'] ?? null;
        if ($devServerUrl !== null && $devServerUrl !== false && (!is_string($devServerUrl) || trim($devServerUrl) === '')) {
            throw new InvalidArgumentException('The assets.vite.dev_server_url configuration must be null, false, or a non-empty URL.');
        }

        $reactRefresh = $configuration['react_refresh'] ?? false;
        if (!is_bool($reactRefresh)) {
            throw new InvalidArgumentException('The assets.vite.react_refresh configuration must be a boolean.');
        }

        $handlePrefix = $configuration['handle_prefix'] ?? ($pluginSlug !== '' ? $pluginSlug : 'maze');
        if (!is_string($handlePrefix) || preg_match('/^[A-Za-z0-9_-]+$/', $handlePrefix) !== 1) {
            throw new InvalidArgumentException('The assets.vite.handle_prefix configuration contains unsupported characters.');
        }

        $assetUrl = $configuration['asset_url'] ?? null;
        if ($assetUrl !== null && (!is_string($assetUrl) || trim($assetUrl) === '')) {
            throw new InvalidArgumentException('The assets.vite.asset_url configuration must be null or a non-empty URL.');
        }

        $buildPath = rtrim($pluginPath, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $buildDirectory);
        $manifestPath = $buildPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $manifest);

        $baseUrl = $assetUrl === null
            ? rtrim($pluginUrl, '/') . '/' . $buildDirectory
            : rtrim($assetUrl, '/');

        return new self($manifestPath, $baseUrl, $hotFilePath, $devServerUrl, $reactRefresh, $handlePrefix);
    }

    /**
     * Create a new Vite asset service.
     *
     * The first two arguments retain the original manifest-reader API. The remaining arguments
     * opt the instance into dev-server discovery and WordPress enqueueing.
     *
     * @param string|false|null $devServerUrl Null reads the hot file; false forces production.
     */
    public function __construct(
        string $manifestPath,
        string $baseUrl,
        ?string $hotFilePath = null,
        string|false|null $devServerUrl = null,
        bool $reactRefresh = false,
        string $clientHandlePrefix = 'maze'
    ) {
        $this->manifestPath = $manifestPath;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->hotFilePath = $hotFilePath;
        $this->configuredDevServerUrl = $devServerUrl;
        $this->reactRefresh = $reactRefresh;
        $this->clientHandlePrefix = $clientHandlePrefix;
    }

    /**
     * Get the built URL for a manifest entry.
     *
     * @throws Exception When the manifest or entry is missing, or the asset path is unsafe.
     */
    public function get(string $entry): string
    {
        $manifest = $this->loadManifest();

        if (!isset($manifest[$entry])) {
            throw new Exception("Asset entry '{$entry}' not found in Vite manifest [{$this->manifestPath}]."); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        return $this->assetUrl($manifest[$entry]['file']);
    }

    /**
     * Get the built CSS URLs for an entry and its static imports.
     *
     * Entry CSS is returned first, followed by imported-chunk CSS in manifest order.
     *
     * @return array<int, string>
     * @throws Exception When the manifest or entry is missing, or an asset path is unsafe.
     */
    public function css(string $entry): array
    {
        $manifest = $this->loadManifest();

        if (!isset($manifest[$entry])) {
            throw new Exception("Asset entry '{$entry}' not found in Vite manifest [{$this->manifestPath}]."); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        $urls = [];
        $seen = [$entry => true];
        $visitImport = function (string $name) use (&$visitImport, &$urls, &$seen, $manifest): void {
            if (isset($seen[$name])) {
                return;
            }
            $seen[$name] = true;
            if (!isset($manifest[$name]) || !is_array($manifest[$name])) {
                throw new Exception('Missing imported Vite entry: ' . $name); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            }

            foreach ($manifest[$name]['imports'] ?? [] as $import) {
                $visitImport($import);
            }
            foreach ($manifest[$name]['css'] ?? [] as $file) {
                $urls[] = $this->assetUrl($file);
            }
        };

        foreach ($manifest[$entry]['css'] ?? [] as $file) {
            $urls[] = $this->assetUrl($file);
        }
        foreach ($manifest[$entry]['imports'] ?? [] as $import) {
            $visitImport($import);
        }

        return array_values(array_unique($urls));
    }

    /**
     * Resolve the development-server URL from configuration or the hot file.
     *
     * @return string|null The validated origin, or null when production assets should be used.
     */
    public function devServerUrl(): ?string
    {
        if ($this->configuredDevServerUrl === false) {
            return null;
        }

        if (is_string($this->configuredDevServerUrl)) {
            return $this->normalizeDevServerUrl($this->configuredDevServerUrl, true);
        }

        if ($this->hotFilePath === null || !static::hotFileAllowed() || !is_readable($this->hotFilePath)) {
            return null;
        }

        $url = file_get_contents($this->hotFilePath);

        return is_string($url) ? $this->normalizeDevServerUrl(trim($url), false) : null;
    }

    /**
     * Whether a hot file may switch the site to a dev server: on any site that is not `production`
     * (`wp_get_environment_type()`), or on a production one with `WP_DEBUG` on. A marker left in a release package
     * must not point a live site at a developer's server. An explicit `dev_server_url` is not affected.
     *
     * @since 0.8.0
     */
    protected static function hotFileAllowed(): bool
    {
        if (\defined('WP_DEBUG') && \constant('WP_DEBUG')) {
            return true;
        }

        if (!\function_exists('wp_get_environment_type')) {
            return true;
        }

        return wp_get_environment_type() !== 'production';
    }

    /**
     * Enqueue a Vite entry through WordPress, selecting the dev server or build manifest.
     *
     * In development the entry imports its own CSS through Vite, so no manifest CSS links are
     * emitted. Built asset filenames are hashed, so WordPress version query arguments are omitted.
     *
     * @throws Exception When the production manifest or entry is missing or invalid.
     */
    public function enqueue(string $entry, string $handle): void
    {
        $devServerUrl = $this->devServerUrl();

        if ($devServerUrl !== null) {
            $clientHandle = $this->clientHandlePrefix . '-vite-client';
            $entryUrl = $devServerUrl . '/' . $this->validateAssetPath($entry);

            $this->registerModuleTagFilter([$clientHandle, $handle]);
            wp_enqueue_script($clientHandle, $devServerUrl . '/@vite/client', [], null, false); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Vite owns development caching and HMR URLs.
            wp_enqueue_script($handle, $entryUrl, [$clientHandle], null, true); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Vite owns development caching and HMR URLs.

            if ($this->reactRefresh) {
                $this->registerReactRefreshPreamble($devServerUrl);
            }

            return;
        }

        $dependencies = $this->wordpressDependencies($entry);
        foreach ($this->css($entry) as $index => $url) {
            $styleHandle = $index === 0 ? "{$handle}-css" : "{$handle}-css-{$index}";
            wp_enqueue_style($styleHandle, $url, [], null); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- production filenames contain Vite content hashes.
        }

        $this->registerModuleTagFilter([$handle]);
        wp_enqueue_script($handle, $this->get($entry), $dependencies, null, true); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- production filenames contain Vite content hashes.
    }

    /**
     * Read optional WordPress script handles from an entry and its imported manifest chunks.
     *
     * @return list<string>
     */
    protected function wordpressDependencies(string $entry): array
    {
        $manifest = $this->loadManifest();
        $handles = [];
        $seen = [];
        $visit = function (string $name) use (&$visit, &$seen, &$handles, $manifest): void {
            if (isset($seen[$name])) {
                return;
            }
            $seen[$name] = true;
            $chunk = $manifest[$name] ?? null;
            if (!is_array($chunk)) {
                throw new Exception('Missing Vite dependency entry.');
            }
            $dependencies = $chunk['wpDependencies'] ?? [];
            if (!is_array($dependencies) || !\Illuminate\MazeSmtp\Support\Arr::isList($dependencies)) {
                throw new InvalidArgumentException('Vite wpDependencies must be a list of script handles.');
            }
            foreach ($dependencies as $handle) {
                if (!is_string($handle) || preg_match('/^[A-Za-z0-9_.-]+$/D', $handle) !== 1) {
                    throw new InvalidArgumentException('A Vite WordPress dependency contains an invalid script handle.');
                }
                $handles[] = $handle;
            }
            foreach ($chunk['imports'] ?? [] as $import) {
                $visit($import);
            }
        };
        $visit($entry);

        return array_values(array_unique($handles));
    }

    /**
     * Load and validate the production manifest once per service instance.
     *
     * @return array<string, mixed>
     * @throws Exception
     */
    protected function loadManifest(): array
    {
        if ($this->loaded) {
            return $this->manifest;
        }

        $path = $this->manifestPath;
        if (!is_file($path) && basename($path) === 'manifest.json' && basename(dirname($path)) !== '.vite') {
            $path = dirname($path) . DIRECTORY_SEPARATOR . '.vite' . DIRECTORY_SEPARATOR . 'manifest.json';
        }
        if (!is_file($path)) {
            throw new Exception("Vite manifest not found at [{$this->manifestPath}]. Run `pnpm build` or configure assets.vite.build_directory."); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        $content = file_get_contents($path);
        if ($content === false) {
            throw new Exception("Unable to read Vite manifest [{$path}]."); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        $manifest = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($manifest)) {
            throw new Exception("Vite manifest [{$path}] must contain an object."); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        foreach ($manifest as $item) {
            if (!is_array($item) || !isset($item['file']) || !is_string($item['file'])) {
                throw new Exception('Each Vite entry must declare a file path.');
            }
            foreach (['css', 'imports'] as $field) {
                if (isset($item[$field])) {
                    if (!is_array($item[$field])) {
                        throw new Exception('Vite CSS/imports must be arrays of paths.');
                    }
                    foreach ($item[$field] as $value) {
                        if (!is_string($value)) {
                            throw new Exception('Vite CSS/imports must contain strings.');
                        }
                    }
                }
            }
        }

        $this->manifest = $manifest;
        $this->loaded = true;

        return $this->manifest;
    }

    /**
     * Print the React Fast Refresh setup before module scripts in the current WordPress header.
     */
    protected function registerReactRefreshPreamble(string $devServerUrl): void
    {
        $hook = function_exists('is_admin') && is_admin() ? 'admin_head' : 'wp_head';
        $key = $hook . '|' . $devServerUrl;
        if (isset(self::$reactRefreshHooks[$key])) {
            return;
        }
        self::$reactRefreshHooks[$key] = true;

        add_action($hook, static function () use ($devServerUrl): void {
            if (!function_exists('wp_print_inline_script_tag')) {
                return;
            }

            $refreshUrl = function_exists('esc_url_raw')
                ? esc_url_raw($devServerUrl . '/@react-refresh')
                : $devServerUrl . '/@react-refresh';
            $encodedUrl = function_exists('wp_json_encode')
                ? wp_json_encode($refreshUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)
                : json_encode($refreshUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);

            if (!is_string($encodedUrl)) {
                return;
            }

            $script = 'import RefreshRuntime from ' . $encodedUrl . ';'
                . 'RefreshRuntime.injectIntoGlobalHook(window);'
                . 'window.$RefreshReg$ = () => {};'
                . 'window.$RefreshSig$ = () => (type) => type;'
                . 'window.__vite_plugin_react_preamble_installed__ = true;';

            wp_print_inline_script_tag($script, [
                'type' => 'module',
                'id' => 'maze-vite-react-refresh-' . substr(sha1($devServerUrl), 0, 12),
            ]);
        }, 1, 0);
    }

    /**
     * Mark the Vite client and entry script tags as ES modules while preserving other attributes.
     *
     * @param list<string> $handles
     */
    protected function registerModuleTagFilter(array $handles): void
    {
        $handles = array_values(array_unique($handles));
        sort($handles);
        $key = implode('|', $handles);
        if (isset(self::$moduleTagFilters[$key])) {
            return;
        }
        self::$moduleTagFilters[$key] = true;

        add_filter('script_loader_tag', static function ($tag, $handle) use ($handles) {
            if (!in_array($handle, $handles, true)) {
                return $tag;
            }

            $tag = preg_replace('/\s+type\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $tag);
            $moduleTag = preg_replace('/<script\b/i', '<script type="module"', $tag, 1);

            return is_string($moduleTag) ? $moduleTag : $tag;
        }, 10, 3);
    }

    /**
     * Validate a hot-file or configured Vite origin.
     *
     * Invalid hot-file contents fall back to the build; invalid explicit configuration is an error.
     */
    protected function normalizeDevServerUrl(string $url, bool $explicit): ?string
    {
        $invalid = static function () use ($explicit): ?string {
            if ($explicit) {
                throw new InvalidArgumentException('The Vite dev-server URL must be an http(s) origin without credentials, a query, or a fragment.');
            }

            return null;
        };

        if ($url === '' || preg_match('/[\x00-\x20<>"\']/', $url) === 1) {
            return $invalid();
        }

        try {
            $parts = wp_parse_url($url);
        } catch (\ValueError) {
            return $invalid();
        }

        if (!is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || array_key_exists('user', $parts)
            || array_key_exists('pass', $parts)
            || array_key_exists('query', $parts)
            || array_key_exists('fragment', $parts)
            || (isset($parts['path']) && !in_array($parts['path'], ['', '/'], true))
            || (isset($parts['port']) && $parts['port'] < 1)
        ) {
            return $invalid();
        }

        return rtrim($url, '/');
    }

    /**
     * Return the URL for a safe path declared in a Vite manifest.
     */
    protected function assetUrl(string $file): string
    {
        return $this->baseUrl . '/' . $this->validateAssetPath($file);
    }

    /**
     * Reject absolute paths and traversal in manifest files and dev-server entry names.
     */
    protected function validateAssetPath(string $file): string
    {
        if (preg_match('#^[A-Za-z0-9_@.-]+(?:/[A-Za-z0-9_@.-]+)*$#D', $file) !== 1 || in_array('..', explode('/', $file), true)) {
            throw new Exception('Invalid Vite asset path.');
        }

        return $file;
    }

    /**
     * Find an existing conventional build directory when no directory was configured.
     */
    protected static function discoverBuildDirectory(string $pluginPath, string $manifest): string
    {
        foreach (['public/build', 'public', 'resources/dist'] as $candidate) {
            $manifestPath = rtrim($pluginPath, '/\\') . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $candidate)
                . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $manifest);
            if (static::manifestExists($manifestPath)) {
                return $candidate;
            }
        }

        return 'public/build';
    }

    /**
     * Determine whether either supported Vite manifest filename exists.
     */
    protected static function manifestExists(string $manifestPath): bool
    {
        if (is_file($manifestPath)) {
            return true;
        }

        if (basename($manifestPath) === 'manifest.json' && basename(dirname($manifestPath)) !== '.vite') {
            return is_file(dirname($manifestPath) . DIRECTORY_SEPARATOR . '.vite' . DIRECTORY_SEPARATOR . 'manifest.json');
        }

        return false;
    }

    /**
     * Normalize a plugin-relative path and reject paths that escape the plugin root.
     */
    protected static function relativePath(mixed $path, string $key): string
    {
        if (!is_string($path) || trim($path) === '') {
            throw new InvalidArgumentException("The {$key} configuration must be a non-empty relative path."); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        $path = str_replace('\\', '/', trim($path));
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path) === 1 || in_array('..', explode('/', $path), true)) {
            throw new InvalidArgumentException("The {$key} configuration must stay inside the plugin directory."); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        return trim($path, '/');
    }
}
