<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Routing\Middleware;

defined('ABSPATH') || exit;

use Closure;
use Illuminate\MazeSmtp\Database\ConnectionInterface;
use Illuminate\MazeSmtp\Http\JsonResponse;
use Illuminate\MazeSmtp\Http\Request;
use Illuminate\MazeSmtp\WordPress\Http\Middleware\Middleware;
use Illuminate\MazeSmtp\Foundation\Application;

// Laravel 13.x: Illuminate\Routing\Middleware\ThrottleRequests
/**
 * Limits the number of requests a user (or, for guests, a client address) can make in a fixed time window.
 *
 * The counters are rows of type `rate_limit` in the shared `illuminate_maze_options` table, under the `plugin`
 * value `<slug>:rate_limit` (apart from the plugin's settings), so the middleware works without the Cache component. The increment is a single `UPDATE`,
 * so concurrent requests cannot both slip under the limit. Guests are told apart by {@see Request::ip()},
 * which only believes forwarding headers from a trusted proxy.
 *
 * @since 0.2.0 Counters live in the options table and the window no longer slides with every request.
 */
class ThrottleRequests extends Middleware
{
    /**
     * Options table the counters live in.
     *
     * @since 0.2.0
     * @var string
     */
    protected const TABLE = 'illuminate_maze_options';

    /**
     * Value of the `type` column for counter rows.
     *
     * @since 0.2.0
     * @var string
     */
    protected const TYPE = 'rate_limit';

    /**
     * Maximum requests per window.
     */
    protected int $maxRequests;

    /**
     * Time window in seconds.
     */
    protected int $windowSeconds;

    /**
     * Rate limit key prefix.
     */
    protected string $prefix;

    /**
     * Create a new rate limit middleware instance.
     */
    public function __construct(int $maxRequests = 60, int $windowSeconds = 60, string $prefix = 'rate_limit')
    {
        $this->maxRequests   = max(1, $maxRequests);
        $this->windowSeconds = max(1, $windowSeconds);
        $this->prefix        = $prefix;
    }

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next, int|string|null $maxRequests = null, int|string|null $windowSeconds = null): mixed
    {
        if ($maxRequests !== null || $windowSeconds !== null) {
            foreach ([$maxRequests, $windowSeconds] as $value) {
                if ($value !== null && (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 1)) {
                    throw new \InvalidArgumentException('Throttle limits must be positive integers (window in seconds).');
                }
            }
            $configured = clone $this;
            $configured->maxRequests = (int) ($maxRequests ?? $this->maxRequests);
            $configured->windowSeconds = (int) ($windowSeconds ?? $this->windowSeconds);
            return $configured->handle($request, $next);
        }
        [$count, $resetsAt] = $this->hit($this->resolveKey($request));

        if ($count > $this->maxRequests) {
            return $this->rateLimitExceeded(max(1, $resetsAt - time()));
        }

        $response = $next($request);

        if ($response instanceof JsonResponse) {
            $response->header('X-RateLimit-Limit', (string) $this->maxRequests);
            $response->header('X-RateLimit-Remaining', (string) max(0, $this->maxRequests - $count));
        }

        return $response;
    }

    /**
     * Resolve the rate limit key for the request.
     */
    protected function resolveKey(Request $request): string
    {
        $user       = $request->user();
        $identifier = $user !== null && $user->ID > 0 ? 'user:' . $user->ID : 'ip:' . ($request->ip() ?? 'unknown');

        return $this->prefix . ':' . hash('sha256', $identifier);
    }

    /**
     * Count one request against the key.
     *
     * @return array{int, int} The number of requests in the current window, this one included, and the
     *                         Unix time the window ends.
     */
    protected function hit(string $key): array
    {
        $driver = $this->driver();
        $table  = $driver->getTable(self::TABLE);
        $plugin = $this->plugin();
        $now    = gmdate('Y-m-d H:i:s');

        // Count inside a window that is still open; a request that finds none opens a new one.
        $updated = $driver->statement(
            "UPDATE `{$table}` SET `option_value` = `option_value` + 1 WHERE `plugin` = %s AND `option_name` = %s AND `ref_id` = 0 AND `type` = %s AND `expires_at` > %s",
            [$plugin, $key, self::TYPE, $now]
        );

        if ($updated === 0 || $updated === false) {
            $resetsAt = time() + $this->windowSeconds;
            $expires  = gmdate('Y-m-d H:i:s', $resetsAt);

            // An ended window is restarted in place: the WHERE on expiry means a request that lost the race
            // cannot reset a window another request has just opened.
            $reset = $driver->statement(
                "UPDATE `{$table}` SET `option_value` = '1', `expires_at` = %s WHERE `plugin` = %s AND `option_name` = %s AND `ref_id` = 0 AND `type` = %s AND `expires_at` <= %s",
                [$expires, $plugin, $key, self::TYPE, $now]
            );

            if ($reset === 0 || $reset === false) {
                $inserted = $driver->insert(self::TABLE, [
                    'plugin'       => $plugin,
                    'version'      => '1.0.0',
                    'option_name'  => $key,
                    'option_value' => '1',
                    'autoload'     => 'no',
                    'type'         => self::TYPE,
                    'ref_id'       => 0,
                    'expires_at'   => $expires,
                ]);

                if ($inserted !== false) {
                    $this->maybePrune($plugin);
                    return [1, $resetsAt];
                }

                // A concurrent request opened or restarted the window first: count against it.
                $driver->statement(
                    "UPDATE `{$table}` SET `option_value` = `option_value` + 1 WHERE `plugin` = %s AND `option_name` = %s AND `ref_id` = 0 AND `type` = %s",
                    [$plugin, $key, self::TYPE]
                );
            } else {
                return [1, $resetsAt];
            }
        }

        $row = $driver->selectRow(
            "SELECT `option_value`, `expires_at` FROM `{$table}` WHERE `plugin` = %s AND `option_name` = %s AND `ref_id` = 0 AND `type` = %s",
            [$plugin, $key, self::TYPE]
        );

        if ($row === null) {
            // The counter could not be stored; refuse rather than run without a limit.
            return [PHP_INT_MAX, time() + $this->windowSeconds];
        }

        $resetsAt = strtotime((string) $row['expires_at'] . ' UTC');

        return [(int) $row['option_value'], $resetsAt === false ? time() + $this->windowSeconds : $resetsAt];
    }

    /**
     * On one new counter in a hundred, delete this plugin's ended windows, so one-off clients do not
     * leave rows behind forever.
     */
    protected function maybePrune(string $plugin): void
    {
        if (random_int(1, 100) !== 1) {
            return;
        }

        $driver = $this->driver();
        $driver->statement(
            "DELETE FROM `{$driver->getTable(self::TABLE)}` WHERE `plugin` = %s AND `type` = %s AND `expires_at` <= %s",
            [$plugin, self::TYPE, gmdate('Y-m-d H:i:s')]
        );
    }

    /**
     * The database driver of the plugin's application.
     */
    protected function driver(): ConnectionInterface
    {
        return Application::getInstance()->make(ConnectionInterface::class);
    }

    /**
     * The options table's `plugin` value for the counters: `<slug>:rate_limit`.
     */
    protected function plugin(): string
    {
        return Application::getInstance()->pluginSlug() . ':' . self::TYPE;
    }

    /**
     * Build the 429 response.
     *
     * @param int $retryAfter Seconds until the window ends.
     */
    protected function rateLimitExceeded(int $retryAfter): JsonResponse
    {
        return (new JsonResponse([
            'success'     => false,
            'message'     => 'Rate limit exceeded. Please try again later.',
            'retry_after' => $retryAfter,
        ], 429))
            ->header('Retry-After', (string) $retryAfter)
            ->header('X-RateLimit-Limit', (string) $this->maxRequests)
            ->header('X-RateLimit-Remaining', '0');
    }
}
