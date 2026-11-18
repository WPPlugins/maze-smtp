<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Database\Eloquent\Concerns;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\Eloquent\Builder;
use Illuminate\MazeSmtp\Support\Str;

// Laravel 13.x: Illuminate\Database\Eloquent\Concerns\HasGlobalScopes
/**
 * Local query scopes: a `scopeActive()` method on the model becomes `Model::active()`.
 *
 * Example:
 *   // In Model
 *   public function scopeActive(Builder $query): Builder
 *   {
 *       return $query->where('status', 'active');
 *   }
 *
 *   // Usage
 *   Task::active()->get();
 */
trait HasGlobalScopes
{
    /**
     * Apply a scope to the query builder.
     *
     * @param string $scope The scope method name (without 'scope' prefix)
     * @param array<mixed> $parameters Additional parameters for the scope
     */
    public static function applyScope(string $scope, array $parameters = []): Builder
    {
        $query = static::query();
        $method = 'scope' . Str::studly($scope);
        $instance = new static();

        if (method_exists($instance, $method)) {
            return $instance->$method($query, ...$parameters);
        }

        throw new \BadMethodCallException(
            sprintf('Scope [%s] does not exist on model [%s]', $scope, static::class) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        );
    }

    /**
     * Handle dynamic static method calls for scopes.
     *
     * @param string $method
     * @param array<mixed> $parameters
     */
    public static function __callStatic(string $method, array $parameters): mixed
    {
        $instance = new static();
        $scopeMethod = 'scope' . Str::studly($method);

        if (method_exists($instance, $scopeMethod)) {
            $query = static::query();
            return $instance->$scopeMethod($query, ...$parameters);
        }

        throw new \BadMethodCallException(
            sprintf('Method [%s] does not exist on model [%s]', $method, static::class) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        );
    }
}
