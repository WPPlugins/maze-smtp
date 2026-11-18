<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Console\Scheduling;

defined('ABSPATH') || exit;

use Closure;
use Illuminate\MazeSmtp\Foundation\Application;

// Laravel 13.x: Illuminate\Console\Scheduling\Schedule
/**
 * The plugin's scheduled tasks, and which of them are due now.
 */
class Schedule
{
    /**
     * All of the events on the schedule.
     *
     * @var array<int, Event>
     */
    protected array $events = [];

    /**
     * The application instance.
     */
    protected Application $app;

    /**
     * Create a new schedule instance.
     */
    public function __construct(Application $app)
    {
        $this->app = $app;
    }

    /**
     * Add a new command event to the schedule.
     */
    public function command(string $command): Event
    {
        $event = new Event($command);
        $this->events[] = $event;
        return $event;
    }

    /**
     * Add a new callback event to the schedule.
     */
    public function call(Closure $callback): Event
    {
        $event = new Event($callback);
        $this->events[] = $event;
        return $event;
    }

    /**
     * Get all of the events on the schedule.
     *
     * @return array<int, Event>
     */
    public function events(): array
    {
        return $this->events;
    }

    /**
     * Get all of the events on the schedule that are due.
     *
     * @return array<int, Event>
     */
    public function dueEvents(): array
    {
        return array_filter($this->events, function (Event $event) {
            return $event->isDue();
        });
    }
}
