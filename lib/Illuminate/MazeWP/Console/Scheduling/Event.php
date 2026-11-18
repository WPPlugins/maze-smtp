<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Console\Scheduling;

defined('ABSPATH') || exit;

use Closure;
use Illuminate\MazeSmtp\Cache\DatabaseLock;
use Illuminate\MazeSmtp\Foundation\Application;

// Laravel 13.x: Illuminate\Console\Scheduling\Event
/**
 * One scheduled task: a closure or a command, its frequency, and whether it may overlap a run still in
 * progress.
 */
class Event
{
    /**
     * The command string to execute.
     */
    public ?string $command = null;

    /**
     * The callback to execute.
     */
    public ?Closure $callback = null;

    /**
     * The cron expression representing the event's frequency.
     */
    public string $expression = '* * * * *';

    /**
     * The timezone the date should be evaluated on.
     */
    public \DateTimeZone|string|null $timezone = null;

    /**
     * The application instance.
     */
    protected ?Application $app = null;

    /**
     * Whether a run is skipped while another run of the event is still going.
     *
     * @since 0.2.0
     */
    protected bool $withoutOverlapping = false;

    /**
     * The name the overlap lock is taken under, when given.
     *
     * @since 0.2.0
     */
    protected ?string $overlapName = null;

    /**
     * Create a new event instance.
     */
    public function __construct(string|Closure $callback)
    {
        if (is_string($callback)) {
            $this->command = $callback;
        } else {
            $this->callback = $callback;
        }
    }

    /**
     * Set the application instance.
     */
    public function setApplication(Application $app): static
    {
        $this->app = $app;
        return $this;
    }

    /**
     * Schedule the event to run daily.
     */
    public function daily(): static
    {
        return $this->cron('0 0 * * *');
    }

    /**
     * Schedule the event to run daily at a specific time (24h format).
     */
    public function at(string $time): static
    {
        if (preg_match('/^([01]?[0-9]|2[0-3]):([0-5][0-9])$/D', $time, $parts) !== 1) {
            throw new \InvalidArgumentException('Scheduled time must be HH:MM in the 24-hour clock.');
        }
        return $this->dailyAt((int) $parts[1], (int) $parts[2]);
    }

    /**
     * Schedule the event to run daily at a specific time.
     */
    public function dailyAt(int $hour, int $minute = 0): static
    {
        return $this->cron("{$minute} {$hour} * * *");
    }

    /**
     * Schedule the event to run hourly.
     */
    public function hourly(): static
    {
        return $this->cron('0 * * * *');
    }

    /**
     * Schedule the event to run every minute.
     */
    public function everyMinute(): static
    {
        return $this->cron('* * * * *');
    }

    /**
     * Set the Cron expression.
     */
    public function cron(string $expression): static
    {
        $this->segments($expression);
        $this->expression = $expression;
        return $this;
    }

    /**
     * Skip a run while another run of this event is still going (on another request or a WP-CLI
     * process), using a named lock ({@see DatabaseLock}). The lock is named after the command, or after
     * the closure's file and line; pass a name to share it between events.
     *
     * @since 0.2.0
     *
     * @param string|null $name The lock's name.
     */
    public function withoutOverlapping(?string $name = null): static
    {
        $this->withoutOverlapping = true;
        $this->overlapName        = $name;

        return $this;
    }

    /**
     * The name of the lock that keeps two runs of this event apart.
     *
     * @since 0.2.0
     */
    public function overlapLockName(): string
    {
        if ($this->overlapName !== null) {
            return 'schedule:' . $this->overlapName;
        }

        if ($this->command !== null) {
            return 'schedule:' . sha1($this->command);
        }

        $source = $this->callback !== null ? new \ReflectionFunction($this->callback) : null;

        return 'schedule:' . sha1($source !== null ? $source->getFileName() . ':' . $source->getStartLine() : $this->expression);
    }

    /**
     * Determine if the event is due to run.
     */
    public function isDue(?\DateTimeInterface $now = null): bool
    {
        $zone = $this->timezone instanceof \DateTimeZone ? $this->timezone
            : ($this->timezone !== null ? new \DateTimeZone($this->timezone) : (function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC')));
        $date = $now === null ? new \DateTimeImmutable('now', $zone) : \DateTimeImmutable::createFromInterface($now)->setTimezone($zone);
        $segments = $this->segments($this->expression);
        $dom = in_array((int) $date->format('j'), $segments[2], true);
        $dow = in_array((int) $date->format('w'), $segments[4], true);
        $fields = preg_split('/\s+/', trim($this->expression)) ?: [];
        $day = str_starts_with($fields[2], '*') || str_starts_with($fields[4], '*') ? $dom && $dow : $dom || $dow;
        return $day && in_array((int) $date->format('i'), $segments[0], true)
            && in_array((int) $date->format('G'), $segments[1], true)
            && in_array((int) $date->format('n'), $segments[3], true);
    }

    /**
     * Numeric five-field cron: lists, ranges, steps; no names, L/W/# or macros.
     * @return list<list<int>>
     */
    protected function segments(string $expression): array
    {
        $fields = preg_split('/\s+/', trim($expression)) ?: [];
        if (count($fields) !== 5) {
            throw new \InvalidArgumentException('A cron expression requires five numeric fields.');
        }
        $out = [];
        foreach ([[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]] as $index => [$min, $max]) {
            $values = [];
            foreach (explode(',', $fields[$index]) as $part) {
                if (!preg_match('/^(\*|[0-9]+(?:-[0-9]+)?)(?:\/([0-9]+))?$/D', $part, $match)) {
                    throw new \InvalidArgumentException('Unsupported cron field: ' . $part); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
                }
                $step = isset($match[2]) ? (int) $match[2] : 1;
                $range = $match[1] === '*' ? [$min, $max] : array_map('intval', explode('-', $match[1]));
                $start = $range[0];
                $end = $range[1] ?? (isset($match[2]) ? $max : $start);
                if ($step < 1 || $step > $max - $min + 1 || $start < $min || $end > $max || $start > $end) {
                    throw new \InvalidArgumentException('Invalid cron bounds or step: ' . $part); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
                }
                for ($value = $start; $value <= $end; $value += $step) {
                    $values[] = $index === 4 && $value === 7 ? 0 : $value;
                }
            }
            $out[] = array_values(array_unique($values));
        }
        return $out;
    }

    protected function expressionPasses(string $value, int $segmentIndex): bool
    {
        return in_array((int) $value, $this->segments($this->expression)[$segmentIndex] ?? [], true);
    }

    /** Whether the most recent run was refused by the overlap lock. */
    public bool $lastRunSkipped = false;

    /**
     * Run the event; with {@see withoutOverlapping()}, only when no other run of it is going.
     *
     * @since 0.2.0 Honours {@see withoutOverlapping()}.
     */
    public function run(Application $app): void
    {
        $this->lastRunSkipped = false;
        if ($this->withoutOverlapping) {
            [$taken] = $app->make(DatabaseLock::class)->attempt($this->overlapLockName(), function () use ($app): void {
                $this->runNow($app);
            });
            $this->lastRunSkipped = !$taken;
            return;
        }

        $this->runNow($app);
    }

    /**
     * Run the event's command or callback.
     *
     * @since 0.2.0
     */
    protected function runNow(Application $app): void
    {
        if ($this->callback) {
            $app->call($this->callback);
        } elseif ($this->command !== null) {
            if ($app->bound('console') && $app->make('console')->hasCommand($this->command)) {
                $app->make('console')->run($this->command);
            } elseif (defined('WP_CLI') && WP_CLI) {
                $code = (int) \WP_CLI::runcommand($this->command, ['return' => 'return_code', 'exit_error' => false]);
                if ($code !== 0) {
                    throw new \RuntimeException('Scheduled WP-CLI command failed with exit code ' . $code); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
                }
            } else {
                throw new \LogicException('Scheduled commands outside WP-CLI require an exact registered Console command name; use a scheduled closure for arguments.');
            }
        }
    }
}
