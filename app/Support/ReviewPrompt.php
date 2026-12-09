<?php
/**
 * Remembers, per admin account, that the dashboard's review request was dismissed.
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

namespace MazeSmtp\Support;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\WordPress\Settings\SettingsRepository;

/**
 * One ref-scoped row per WordPress user, keyed by the user ID, in the plugin's options table. Storage goes through the
 * settings repository, and uninstall already clears every row the plugin owns, so the flag is removed with the rest.
 *
 * @since 1.5.0
 */
final class ReviewPrompt
{
    /** The settings key of the dismissal row. */
    public const DISMISSED = 'review_dismissed';

    public function __construct(private SettingsRepository $store)
    {
    }

    /** Whether this admin account has dismissed the review request. Account 0 (no user) never has. */
    public function dismissedBy(int $userId): bool
    {
        return $userId > 0 && (bool) $this->store->getByRef(self::DISMISSED, $userId, false);
    }

    /** Record the dismissal for this admin account. Returns false when the account is 0 or the store refused the write. */
    public function dismiss(int $userId): bool
    {
        return $userId > 0 && $this->store->setWithRef(self::DISMISSED, $userId, true, 'entity');
    }
}
