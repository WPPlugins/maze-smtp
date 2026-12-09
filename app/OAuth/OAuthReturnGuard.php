<?php
/**
 * Checks a returned authorization before its code is exchanged.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\OAuth;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Cache\DatabaseLock;
use Illuminate\MazeSmtp\WordPress\Settings\SettingsRepository;

/**
 * A state is good for one exchange: it must be signed, issued for this site and this connection, and not used before.
 * The used marker is a transient in the plugin's own store and lasts as long as the state is valid.
 *
 * @since 1.2.0
 */
final class OAuthReturnGuard
{
    public function __construct(
        protected SettingsRepository $store,
        protected DatabaseLock $lock,
    ) {
    }

    /**
     * @since 1.2.0
     */
    public function accepts(string $state, int $connectionId, string $provider): bool
    {
        $decoded = OAuthState::decode($state);
        if ($decoded === null || $decoded['connection_id'] !== $connectionId || $decoded['provider'] !== $provider) {
            return false;
        }

        if ($decoded['site_url'] === '' || !hash_equals(site_url(), $decoded['site_url'])) {
            return false;
        }

        return !$this->store->getTransient($this->marker($state));
    }

    /**
     * Mark a state used once its code was exchanged and the tokens were saved.
     *
     * @since 1.2.0
     */
    /**
     * Claim the state for one exchange. The check and the claim run under a database lock, so two callbacks that carry the
     * same valid state cannot both claim it: the second one is refused.
     */
    public function consume(string $state): bool
    {
        $marker = $this->marker($state);

        [$locked, $claimed] = $this->lock->attempt($marker, function () use ($marker): bool {
            if ($this->store->getTransient($marker) !== null) {
                return false;
            }

            return $this->store->setTransient($marker, '1', OAuthState::MAX_AGE_SECONDS);
        });

        return $locked && $claimed === true;
    }

    /**
     * A key that does not reveal the state: a hash of it.
     */
    private function marker(string $state): string
    {
        return 'oauth_return_used_' . hash('sha256', $state);
    }
}
