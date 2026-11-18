<?php

declare (strict_types = 1);

namespace Illuminate\MazeSmtp\Auth\Access;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\Eloquent\Model;
use Illuminate\MazeSmtp\WordPress\Auth\Access\Policy;

// Laravel 13.x: Illuminate\Auth\Access\Gate
/**
 * Answers "may this user do this?" for one plugin through the policy registered for a model class, checked
 * against a WordPress user id (the current user when none is given). `authorize()` throws an `AuthorizationException`
 * (code 403), which the error handler renders as 403.
 */
class Gate {
    /**
     * Registered policy mappings.
     *
     * @var array<string, string>
     */
    protected static array $policies = [];

    /**
     * Register a policy for a model class.
     */
    public static function policy(string $modelClass, string $policyClass): void {
        static::$policies[$modelClass] = $policyClass;
    }

    /**
     * Get the policy for a model.
     */
    public static function getPolicyFor(string | Model $model): ?Policy {
        $class = is_string($model) ? $model : get_class($model);

        if (!isset(static::$policies[$class])) {
            // Try convention-based resolution
            $policyClass = str_replace('\\Models\\', '\\Policies\\', $class) . 'Policy';
            if (class_exists($policyClass)) {
                static::$policies[$class] = $policyClass;
            } else {
                return null;
            }
        }

        $policyClass = static::$policies[$class];

        // Built by the plugin's container, so a policy can take constructor dependencies.
        $policy = \Illuminate\MazeSmtp\Foundation\Application::hasInstance()
            ? \Illuminate\MazeSmtp\Foundation\Application::getInstance()->make($policyClass)
            : new $policyClass();

        if (!$policy instanceof Policy) {
            throw new \InvalidArgumentException(sprintf('Policy [%s] for [%s] must extend %s.', $policyClass, $class, Policy::class)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        return $policy;
    }

    /**
     * Determine if the given ability is allowed for the user.
     *
     * @param string $ability The ability to check (view, create, update, delete)
     * @param string|Model $model The model class or instance
     */
    public static function allows(string $ability, string | Model $model, ?int $userId = null): bool {
        $userId = $userId ?? get_current_user_id();
        $policy = static::getPolicyFor($model);

        if ($policy === null) {
            return false;
        }

        // Check before() hook
        $beforeResult = $policy->before($userId, $ability);
        if ($beforeResult !== null) {
            return $beforeResult;
        }

        // Call the specific ability method
        if (method_exists($policy, $ability)) {
            $reflection = new \ReflectionMethod($policy, $ability);
            $paramCount = $reflection->getNumberOfParameters();

            if ($model instanceof Model) {
                return (bool) $policy->$ability($userId, $model);
            }

            // Class string passed: only pass userId if method accepts 1 param,
            // otherwise pass null as the model argument
            if ($paramCount > 1) {
                // An ability that needs a model instance cannot answer a class-level check: deny it.
                $type = $reflection->getParameters()[1]->getType();
                if ($type !== null && !$type->allowsNull()) {
                    return false;
                }

                return (bool) $policy->$ability($userId, null);
            }

            return (bool) $policy->$ability($userId);
        }

        return false;
    }

    /**
     * Determine if the given ability is denied.
     */
    public static function denies(string $ability, string | Model $model, ?int $userId = null): bool {
        return !static::allows($ability, $model, $userId);
    }

    /**
     * Authorize an action or throw an exception.
     *
     * @throws AuthorizationException When the ability is denied.
     */
    public static function authorize(string $ability, string | Model $model, ?int $userId = null): void {
        if (static::denies($ability, $model, $userId)) {
            throw new AuthorizationException();
        }
    }

    /**
     * Check if a user can perform an action.
     */
    public static function can(string $ability, string | Model $model, ?int $userId = null): bool {
        return static::allows($ability, $model, $userId);
    }

    /**
     * Check if a user cannot perform an action.
     */
    public static function cannot(string $ability, string | Model $model, ?int $userId = null): bool {
        return static::denies($ability, $model, $userId);
    }
}
