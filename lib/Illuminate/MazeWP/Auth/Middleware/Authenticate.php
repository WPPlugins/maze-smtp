<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Auth\Middleware;

defined('ABSPATH') || exit;

use Closure;
use Illuminate\MazeSmtp\Http\JsonResponse;
use Illuminate\MazeSmtp\Http\Request;
use Illuminate\MazeSmtp\WordPress\Http\Middleware\Middleware;

// Laravel 13.x: Illuminate\Auth\Middleware\Authenticate
/**
 * Lets a request through only for a logged-in WordPress user, optionally holding a capability.
 */
class Authenticate extends Middleware
{
    /**
     * Required capability (null = just check auth).
     */
    protected ?string $capability = null;

    /**
     * Whether to log authentication failures.
     */
    protected bool $logFailures = true;

    /**
     * Create a new auth middleware instance.
     *
     * @param string|null $capability Optional capability to check (e.g., 'edit_posts')
     */
    public function __construct(?string $capability = null)
    {
        $this->capability = $capability;
    }

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        // Check if user is authenticated
        if (!$request->isAuthenticated()) {
            $this->logAuthFailure($request, 'unauthenticated');
            return JsonResponse::unauthorized('You must be logged in to access this resource.');
        }

        // Check capability if specified
        if ($this->capability !== null) {
            if (!$this->userHasCapability($this->capability)) {
                $this->logAuthFailure($request, 'insufficient_capability', $this->capability);
                return JsonResponse::forbidden('You do not have permission to perform this action.');
            }
        }

        return $next($request);
    }

    /**
     * Check if the current user has the specified capability.
     */
    protected function userHasCapability(string $capability): bool
    {
        if (function_exists('current_user_can')) {
            return current_user_can($capability);
        }

        return false;
    }

    /**
     * Log authentication failure for security monitoring.
     *
     * @since 0.2.0 Writes to the `core` log channel (when a site has switched it on) instead of PHP's
     *               error log; `timestamp` is UTC.
     */
    protected function logAuthFailure(Request $request, string $reason, ?string $capability = null): void
    {
        if (!$this->logFailures) {
            return;
        }

        $data = [
            'type' => 'auth_failure',
            'reason' => $reason,
            'ip' => $request->ip(),
            'path' => $request->path(),
            'method' => $request->method(),
            'user_agent' => $request->header('User-Agent'),
            'timestamp' => gmdate('Y-m-d H:i:s'),
        ];

        if ($capability !== null) {
            $data['required_capability'] = $capability;
        }

        // Get current user if authenticated
        if (function_exists('get_current_user_id')) {
            $userId = get_current_user_id();
            if ($userId > 0) {
                $data['user_id'] = $userId;
            }
        }

        if (\Illuminate\MazeSmtp\Foundation\Application::hasInstance()) {
            try {
                $logger = \Illuminate\MazeSmtp\Foundation\Application::getInstance()->make(\Illuminate\MazeSmtp\Log\Logger::class);
                if ($logger->isEnabled()) {
                    $logger->warning('Request rejected by the authentication middleware.', $data);
                }
            } catch (\Throwable) {
                // intentionally silent: a failed log write must not change the response to the caller.
            }
        }

        // Dispatched after the failure was logged, so a plugin can forward it to its own security monitoring
        // with an ordinary listener (`$events->listen(AuthenticationFailed::class, ...)`).
        if (\Illuminate\MazeSmtp\Foundation\Application::hasInstance()) {
            \Illuminate\MazeSmtp\Foundation\Application::getInstance()->make('events')->dispatch(new \Illuminate\MazeSmtp\WordPress\Auth\Events\AuthenticationFailed($data));
        }
    }

    /**
     * Set the required capability.
     */
    public function requireCapability(string $capability): static
    {
        $this->capability = $capability;
        return $this;
    }

    /**
     * Disable failure logging.
     */
    public function withoutLogging(): static
    {
        $this->logFailures = false;
        return $this;
    }

    /**
     * Static factory for common capability checks.
     */
    public static function can(string $capability): static
    {
        return new static($capability);
    }
}
