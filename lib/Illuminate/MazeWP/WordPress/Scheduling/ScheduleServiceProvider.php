<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Scheduling;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Console\Scheduling\Schedule;
use Illuminate\MazeSmtp\Console\Scheduling\ScheduleRunCommand;
use Illuminate\MazeSmtp\Support\ServiceProvider;

// Maze-native: WP-Cron drives the schedule instead of the system crontab
/**
 * Scheduling component: a once-a-minute WP-Cron event per plugin (`<plugin-slug>_schedule_run`) runs the
 * due tasks. Registered through the plugin profile (`Scheduling`).
 */
class ScheduleServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     */
    public function register(): void
    {
        $this->app->singleton(Schedule::class, function ($app) {
            return new Schedule($app);
        });
    }

    /**
     * The once-a-minute WP-Cron hook that runs a plugin's schedule: `<plugin-slug>_schedule_run`.
     *
     * @since 0.2.0
     *
     * @param string $pluginSlug The plugin slug.
     * @return string
     */
    public static function cronHook(string $pluginSlug): string
    {
        return $pluginSlug . '_schedule_run';
    }

    // Differs from Laravel: a once-a-minute WP-Cron event per plugin runs the schedule, not the system crontab
    /**
     * Boot the service provider.
     */
    public function boot(): void
    {
        // `wp <plugin-slug> schedule:run`, when the plugin also registers the Console component.
        $this->commands(ScheduleRunCommand::class);

        // Add minutely interval if not exists (WP doesn't have it by default)
        add_filter('cron_schedules', function ($schedules) {
            $schedules['minute'] = [
                'interval' => 60,
                'display' => 'Once Every Minute',
            ];
            return $schedules;
        });

        // Register the master cron hook (plugin-specific)
        $hookName = static::cronHook($this->app->pluginSlug());

        add_action($hookName, function () {
            $schedule = $this->app->make(Schedule::class);
            $events = $schedule->events();

            foreach ($events as $event) {
                // One failing task must not stop the others due this minute.
                try {
                    if ($event->isDue()) {
                        $event->run($this->app);
                    }
                } catch (\Throwable $e) {
                    $this->app->make(\Illuminate\MazeSmtp\Foundation\Exceptions\Handler::class)->report($e);
                }
            }
        });

        // Ensure the cron event is scheduled (Only in admin or CLI to save performance)
        if (is_admin() || $this->app->runningInConsole()) {
            if (!wp_next_scheduled($hookName)) {
                wp_schedule_event(time(), 'minute', $hookName);
            }
        }
    }
}
