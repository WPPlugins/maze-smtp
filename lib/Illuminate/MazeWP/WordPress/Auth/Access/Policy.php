<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Auth\Access;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\Eloquent\Model;

// Maze-native: a policy base class whose abilities all deny; Laravel policies are plain classes using HandlesAuthorization
/**
 * The authorization rules for one model class, one method per ability. As shipped every ability denies,
 * as Laravel denies an ability a policy does not define: a subclass overrides each ability it grants, so a
 * policy that implements only `view` cannot open `update` or `delete` by accident. `before()` may answer
 * for all of them, for example to let an administrator through.
 *
 * @since 0.2.0 Every ability denies by default; before, view, create, update and delete allowed everyone.
 */
abstract class Policy
{
    /**
     * Perform pre-authorization checks.
     * Return true to allow, false to deny, null to continue to specific method.
     */
    public function before(int $userId, string $ability): ?bool
    {
        // Override in child class for global checks (e.g., admin bypass)
        return null;
    }

    /**
     * Determine if the user can view any models.
     */
    public function viewAny(int $userId): bool
    {
        return false;
    }

    /**
     * Determine if the user can view the model.
     */
    public function view(int $userId, Model $model): bool
    {
        return false;
    }

    /**
     * Determine if the user can create models.
     */
    public function create(int $userId): bool
    {
        return false;
    }

    /**
     * Determine if the user can update the model.
     */
    public function update(int $userId, Model $model): bool
    {
        return false;
    }

    /**
     * Determine if the user can delete the model.
     */
    public function delete(int $userId, Model $model): bool
    {
        return false;
    }

    /**
     * Determine if the user can restore the model.
     */
    public function restore(int $userId, Model $model): bool
    {
        return false;
    }

    /**
     * Determine if the user can permanently delete the model.
     */
    public function forceDelete(int $userId, Model $model): bool
    {
        return false;
    }
}
