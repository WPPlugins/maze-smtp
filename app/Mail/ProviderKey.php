<?php
/**
 * The state of a message's provider idempotency key: whether a send may already have reached the provider, and what a
 * retry must do about it.
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

/**
 * A message sent with a provider's idempotency key stays on that connection while its outcome is unknown: a second
 * connection has no such key, so a copy could go out through it. The state is saved before each request and settled
 * after its result:
 *
 * - `sending`: a request is open, or was interrupted before its result was saved.
 * - `unknown`: a request may have reached the provider. It never returns to null, because an earlier request may have
 *   been accepted, even when a later one is refused.
 * - null: no request may have reached the provider, so the router chooses the connection as for any message.
 *
 * @since 1.5.0
 */
final class ProviderKey
{
    public const SENDING = 'sending';

    public const UNKNOWN = 'unknown';

    /** What a retry does: the router chooses, the pinned connection sends, or the message ends. */
    public const ROUTE = 'route';

    public const PINNED = 'pinned';

    public const UNAVAILABLE = 'unavailable';

    public const EXPIRED = 'expired';

    /**
     * The state to save before a request is sent.
     *
     * @since 1.5.0
     */
    public static function beforeSend(?string $state): string
    {
        return $state === null ? self::SENDING : self::UNKNOWN;
    }

    /**
     * The state to save after a request returned. `$mayHold` says the provider may hold the message.
     *
     * @since 1.5.0
     */
    public static function afterSend(?string $state, bool $mayHold): ?string
    {
        return $mayHold || $state === self::UNKNOWN ? self::UNKNOWN : null;
    }

    /**
     * Whether a send may have reached the provider.
     *
     * @since 1.5.0
     */
    public static function ambiguous(?string $state): bool
    {
        return $state === self::SENDING || $state === self::UNKNOWN;
    }

    /**
     * What a retry does with its key. `$startedAt` is the UTC time the key was first saved, as `Y-m-d H:i:s`. A key whose
     * lifetime has passed is no longer matched by the provider, so the retry would not be safe.
     *
     * @since 1.5.0
     */
    public static function retryPlan(?string $state, bool $pinnedAvailable, ?string $startedAt, int $lifetime, int $now): string
    {
        if (!self::ambiguous($state)) {
            return self::ROUTE;
        }

        if (!$pinnedAvailable) {
            return self::UNAVAILABLE;
        }

        $started = $startedAt === null ? false : strtotime($startedAt . ' UTC');
        if ($started === false || $now - $started >= $lifetime) {
            return self::EXPIRED;
        }

        return self::PINNED;
    }
}
