<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Auth\Events;

defined('ABSPATH') || exit;

// Maze-native: a request was rejected by the authentication middleware; Laravel's Failed event is about credentials
/**
 * Dispatched when the authentication middleware rejects a request, after the failure has been written to the
 * `core` log channel (when the plugin switched it on).
 */
final class AuthenticationFailed
{
    /**
     * @param array<string, mixed> $data `type` (`auth_failure`), `reason`, `ip`, `path`, `method`, `user_agent`,
     *        `timestamp`, `required_capability` when a capability was checked and `user_id` when a user was logged in.
     */
    public function __construct(public readonly array $data)
    {
    }
}
