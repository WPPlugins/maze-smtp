<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Foundation;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Support\Arr;

use Illuminate\MazeSmtp\Database\Migrations\Migrator;
use Illuminate\MazeSmtp\Foundation\Application;
use Illuminate\MazeSmtp\Foundation\Bootstrap\BootProviders;
use Illuminate\MazeSmtp\Foundation\Bootstrap\RegisterProviders;
use Illuminate\MazeSmtp\WordPress\Foundation\Bootstrap\RegisterComponents;
use Illuminate\MazeSmtp\WordPress\Foundation\Bootstrap\RegisterLifecycleHooks;
use Illuminate\MazeSmtp\WordPress\Foundation\Bootstrap\RegisterPluginBindings;
use Illuminate\MazeSmtp\WordPress\Contracts\BootstrapperInterface;
use Illuminate\MazeSmtp\WordPress\Contracts\ServiceProviderInterface;
use Illuminate\MazeSmtp\WordPress\Settings\SettingsRepository;

// Maze-native: the WordPress plugin a plugin extends; Laravel configures its one application through ApplicationBuilder
/**
 * A plugin's entry point: what it is made of, declared in properties, and how it boots.
 *
 * The synced package profile names the optional framework components, and the subclass names its service
 * providers (`$providers`). {@see boot()} runs a list of bootstrap steps ({@see bootstrappers()}) against
 * the plugin's own {@see Application}, so a plugin adds, replaces or reorders a step without copying the
 * rest. Each plugin on a site gets its own application; nothing is shared with another plugin's copy.
 */
abstract class Plugin
{
    /**
     * The application instance.
     */
    protected Application $app;

    /**
     * The plugin file path.
     */
    protected string $pluginFile;

    /**
     * Indicates if the plugin has been booted.
     */
    protected bool $booted = false;

    /**
     * The service providers to register.
     *
     * @var array<class-string<ServiceProviderInterface>>
     */
    protected array $providers = [];

    /** Stable storage/hook identity. Keep the existing deployed ID when adopting this property. */
    protected string $slug = '';

    /**
     * Settings key holding the plugin version whose migrations last ran on this site.
     *
     * @since 0.2.0
     * @var string
     */
    public const SCHEMA_VERSION_KEY = '_maze_schema_version';

    /**
     * Create a new plugin instance.
     *
     * @param string $pluginFile The main plugin file path.
     */
    public function __construct(string $pluginFile)
    {
        $this->pluginFile = $pluginFile;
        $this->app = new Application(dirname($pluginFile), $this->slug !== '' ? $this->slug : null, $pluginFile);
        // The main file WordPress loaded is the plugin's identity (header, slug); never a guessed file.
        $this->app->setPluginFile($pluginFile);
    }

    /**
     * Get the application instance.
     */
    public function app(): Application
    {
        return $this->app;
    }

    /**
     * Get the plugin file path.
     */
    public function pluginFile(): string
    {
        return $this->pluginFile;
    }

    /**
     * Get the plugin directory path.
     */
    public function basePath(string $path = ''): string
    {
        return $this->app->basePath($path);
    }

    /**
     * Get the plugin URL.
     */
    public function url(string $path = ''): string
    {
        return $this->app->pluginUrl($path);
    }

    /**
     * Boot the plugin: bind it into its application, then run each of {@see bootstrappers()} in order.
     */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->app->instance('plugin', $this);
        $this->app->instance(self::class, $this);
        $this->app->instance('plugin.file', $this->pluginFile);

        $this->app->bootstrapWith($this->bootstrappers());

        $this->booted = true;
    }

    /**
     * The steps {@see boot()} runs, in order. Override to add, replace or reorder a step; each is resolved
     * from the plugin's container, so a step may take dependencies in its constructor.
     *
     * @since 0.2.0
     *
     * @return list<class-string<BootstrapperInterface>>
     */
    protected function bootstrappers(): array
    {
        return [
            RegisterPluginBindings::class,
            RegisterComponents::class,
            RegisterProviders::class,
            RegisterLifecycleHooks::class,
            BootProviders::class,
        ];
    }

    /**
     * The names of the framework components this plugin registers.
     *
     * @return list<string>
     */
    public function components(): array
    {
        // The visible runtime marker travels with the generated copy, even when a plugin does not ship
        // its development composer.json. Keep reading the old hidden marker for existing synced copies.
        $copyPath = dirname(__DIR__, 2);
        $markerPath = $copyPath . '/maze-sync.json';
        if (!is_file($markerPath)) {
            $markerPath = $copyPath . '/.maze-sync';
        }
        if (!is_file($markerPath)) {
            throw new \UnexpectedValueException('The copied Maze profile is missing; run mazemvc sync.');
        }

        $marker = json_decode((string) file_get_contents($markerPath), true);
        $profile = is_array($marker) ? ($marker['profile'] ?? null) : null;
        $selectedComponents = is_array($profile) ? ($profile['components'] ?? null) : null;
        if (!is_array($selectedComponents) || !Arr::isList($selectedComponents)) {
            throw new \UnexpectedValueException('The copied Maze profile has an invalid components list.');
        }
        foreach ($selectedComponents as $component) {
            if (!is_string($component)) {
                throw new \UnexpectedValueException('The copied Maze profile contains a non-string component.');
            }
        }

        return $selectedComponents;
    }

    /**
     * The plugin's service providers, in registration order.
     *
     * @since 0.2.0
     *
     * @return array<class-string<ServiceProviderInterface>>
     */
    public function providers(): array
    {
        return $this->providers;
    }

    /**
     * The class whose static `uninstall()` runs when the plugin is deleted, or null for none.
     *
     * @since 0.2.0
     *
     * @return class-string|null
     */
    public function uninstallerClass(): ?string
    {
        return $this->getUninstallerClass();
    }

    /**
     * Migrations declared by class, keyed by migration name.
     *
     * Normally empty: the plugin's migrations are the date-named files in
     * `database/Migrations/` (`YYYY_MM_DD_HHMMSS_<description>.php`, each returning a
     * migration instance), which {@see migrationRunner()} discovers and keys by file name,
     * and the framework's own tables come from {@see frameworkMigrations()}. A key is
     * recorded in `illuminate_maze_migrations` and must never change once shipped.
     *
     * @return array<string, class-string<\Illuminate\MazeSmtp\Database\Migrations\Migration>>
     */
    protected function migrations(): array
    {
        return [];
    }

    /**
     * The framework migrations this plugin runs, by file name: the shared options table, the only
     * migration the framework ships. A plugin that uses the queue's database driver or model revisions
     * publishes those tables into its own `database/Migrations/` with `wp <plugin-slug> make:queue-table`
     * or `make:revisions-table`.
     *
     * @since 0.2.0
     *
     * @return list<string> File names (without `.php`) under the framework's `Database/Migrations/`.
     */
    protected function frameworkMigrations(): array
    {
        return ['2026_09_20_000001_create_illuminate_maze_options_table'];
    }

    /**
     * A migration runner for this plugin: the framework's own tables ({@see frameworkMigrations()},
     * recorded under `core`), the declared {@see migrations()}, and every date-named file in the
     * plugin's `database/Migrations/` directory, recorded under the plugin's slug and version.
     *
     * Bound as a singleton (`Migrator::class`) so activation, upgrade checks,
     * repair and the `migrate` console command all share one definition.
     */
    public function migrationRunner(): Migrator
    {
        $runner = new Migrator([], $this->app);

        $frameworkDirectory = dirname(__DIR__, 2) . '/Database/Migrations';
        foreach ($this->frameworkMigrations() as $name) {
            $runner->load($frameworkDirectory . '/' . $name . '.php');
        }

        foreach ($this->migrations() as $name => $class) {
            $runner->register($name, $class);
        }

        $directory = $this->app->databasePath('Migrations');
        if (is_dir($directory)) {
            $runner->discover($directory);
        }

        return $runner;
    }

    /**
     * Get the uninstaller class for this plugin.
     * Override in child class to provide a custom uninstaller.
     *
     * @return class-string|null
     */
    protected function getUninstallerClass(): ?string
    {
        return null;
    }

    /**
     * Run plugin activation tasks: by default, the pending migrations (the framework's options table and the
     * plugin's `database/Migrations/`). An override that still wants its tables calls `parent::activate()`.
     *
     * @since 0.2.0 Runs the pending migrations; before, it did nothing.
     */
    public function activate(): void
    {
        // WordPress passes `$network_wide`; read it this way so overrides declared `activate(): void` stay compatible.
        $networkWide = (bool) (func_get_args()[0] ?? false);

        if ($networkWide && function_exists('is_multisite') && is_multisite() && function_exists('get_sites')) {
            foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
                $this->migrateSite((int) $siteId);
            }

            return;
        }

        $this->migrate();
    }

    /**
     * Run the pending migrations on the current site and record the plugin version they belong to.
     *
     * A fresh runner each time: its table names follow the site that is current now.
     *
     * @since 0.2.0
     * @since 0.8.0 The version is not recorded when another request held the migration lock.
     */
    public function migrate(): void
    {
        $runner = $this->migrationRunner();
        $runner->run();

        // Another request held the migration lock, so nothing ran: leave the version unrecorded and let the next
        // request's maybeUpgrade() run the pending migrations.
        if ($runner->wasSkipped()) {
            return;
        }

        $this->app->make(\Illuminate\MazeSmtp\WordPress\Settings\SettingsRepository::class)
            ->set(self::SCHEMA_VERSION_KEY, $this->app->pluginVersion(), 'yes');
    }

    /**
     * Run the pending migrations on one site of a network.
     *
     * @since 0.2.0
     */
    public function migrateSite(int $siteId): void
    {
        switch_to_blog($siteId);
        try {
            $this->migrate();
        } finally {
            restore_current_blog();
        }
    }

    /**
     * After an update (the version in the plugin header differs from the one last migrated), run the pending
     * migrations once; activation alone never sees an update. A failure is reported and retried on the next
     * request rather than stopping the site.
     *
     * @since 0.2.0
     */
    public function maybeUpgrade(): void
    {
        try {
            // The version is an autoloaded setting: the shared repository reads it with the plugin's other
            // autoloaded settings in one query, which the rest of the request then reads from memory.
            $settings = $this->app->make(SettingsRepository::class);
            if ($settings->get(self::SCHEMA_VERSION_KEY) === $this->app->pluginVersion()) {
                return;
            }

            $this->migrate();
        } catch (\Throwable $e) {
            $this->app->make(\Illuminate\MazeSmtp\Foundation\Exceptions\Handler::class)->report($e);
        }
    }

    /**
     * Run plugin deactivation tasks.
     */
    public function deactivate(): void
    {
        // Override in child class
    }

    /**
     * Called on 'plugins_loaded' hook.
     */
    public function onPluginsLoaded(): void
    {
        // Override in child class
    }

    /**
     * Called on 'init' hook.
     */
    public function onInit(): void
    {
        // Override in child class
    }

    /**
     * Check if the plugin is booted.
     */
    public function isBooted(): bool
    {
        return $this->booted;
    }

    /**
     * Get the plugin slug.
     */
    public function slug(): string
    {
        return $this->app->pluginSlug();
    }

    /**
     * Get the plugin text domain.
     */
    public function textDomain(): string
    {
        return $this->slug();
    }

    /**
     * Register a bundled translation directory for consumers that call this legacy helper.
     * WordPress.org language packs load automatically; private plugins may still ship local catalogs.
     */
    protected function loadTextDomain(): void
    {
        if (function_exists('load_plugin_textdomain')) {
            load_plugin_textdomain( // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- retained for consumers with bundled translations; it registers their custom languages directory.
                $this->textDomain(),
                false,
                $this->slug() . '/languages'
            );
        }
    }
}
