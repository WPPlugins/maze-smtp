<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Console\Scheduling;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Console\Command;

// Laravel 13.x: Illuminate\Console\Scheduling\ScheduleRunCommand
/**
 * Runs the plugin's due tasks from WP-CLI (`wp <plugin-slug> schedule:run`).
 */
class ScheduleRunCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected string $name = 'schedule:run';

    /**
     * The console command description.
     *
     * @var string
     */
    protected string $description = 'Run the scheduled commands';

    /**
     * Execute the console command.
     */
    public function handle(array $args, array $assocArgs): void
    {
        $schedule = $this->app->make(Schedule::class);
        $events = $schedule->events();

        if (empty($events)) {
            $this->info('No scheduled commands are ready to run.');
            return;
        }

        $failed = 0;
        foreach ($events as $event) {
            $commandName = $event->command ?? 'Closure';
            $this->info("Running scheduled command: " . $commandName);

            try {
                if (!$event->isDue()) {
                    continue;
                }
                $event->run($this->app);
                $this->log('info', "Scheduled command " . ($event->lastRunSkipped ? 'skipped (overlap)' : 'executed') . ": {$commandName}");
            } catch (\Throwable $e) {
                $failed++;
                $this->warning("Failed to run command: " . $e->getMessage());
                $this->log('error', "Scheduled command failed ({$commandName}): " . $e->getMessage());
            }
        }
        if ($failed > 0) {
            $this->error(sprintf('%d scheduled task(s) failed.', $failed));
        }
    }

    /**
     * Write to the plugin's log when the Log component is bound.
     */
    private function log(string $level, string $message): void
    {
        if ($this->app !== null && $this->app->bound('log')) {
            $this->app->make('log')->{$level}($message);
        }
    }
}
