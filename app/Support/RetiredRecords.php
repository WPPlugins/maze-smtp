<?php
/**
 * Removes the settings record that an earlier release stored for a feature Free no longer has.
 *
 * @package MazeSmtp
 * @since   1.3.0
 */

declare(strict_types=1);

namespace MazeSmtp\Support;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\WordPress\Settings\SettingsRepository;

/**
 * MazeSMTP 1.2.0 saved the failure alert's settings in Free, including its encrypted bot token. Free 1.3.0 reads none of
 * it, so the first admin request after the upgrade deletes the record once (decision 012). A flag records that the
 * deletion ran, so later requests do not query for the record again.
 *
 * @since 1.3.0
 */
final class RetiredRecords
{
    /** The settings key of the retired alert record. */
    public const ALERT_RECORD = 'telegram_alert';

    /** The settings key that records the deletion ran. */
    public const CLEARED_FLAG = 'retired_alert_cleared';

    /**
     * Delete the retired record the first time this runs, and do nothing after that.
     *
     * @since 1.3.0
     * @return bool `true` when this call ran the deletion; `false` when it had already run.
     */
    public static function clearOnce(SettingsRepository $settings): bool
    {
        if ((bool) $settings->get(self::CLEARED_FLAG, false)) {
            return false;
        }

        // Deleting an absent record changes nothing, so a fresh install takes the same path.
        $settings->delete(self::ALERT_RECORD);
        $settings->set(self::CLEARED_FLAG, true);

        return true;
    }
}
