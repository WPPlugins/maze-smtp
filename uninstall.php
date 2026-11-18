<?php
/**
 * Runs when MazeSMTP is deleted. The log, connections and settings stay unless the owner switched on
 * "Delete all data when the plugin is deleted" (OD-14); WP-Cron events are always removed.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

$maze_smtp_framework = '';
foreach ([
    __DIR__ . '/lib/Illuminate/MazeWP/autoload.php',
    __DIR__ . '/vendor/Illuminate/MazeWP/autoload.php', // Development checkout; releases package the framework under lib/.
] as $maze_smtp_framework_candidate) {
    if (is_readable($maze_smtp_framework_candidate)) {
        $maze_smtp_framework = $maze_smtp_framework_candidate;
        break;
    }
}
if ($maze_smtp_framework === '') {
    return;
}
require_once $maze_smtp_framework;

$maze_smtp_db       = new \Illuminate\MazeSmtp\Database\MySqlConnection();
$maze_smtp_settings = new \Illuminate\MazeSmtp\WordPress\Settings\SettingsRepository('maze-smtp', $maze_smtp_db);

wp_unschedule_hook('maze-smtp_schedule_run');

if (!filter_var($maze_smtp_settings->get('delete_data_on_uninstall', false), FILTER_VALIDATE_BOOLEAN)) {
    return;
}

$maze_smtp_uninstaller = new \Illuminate\MazeSmtp\WordPress\Foundation\Uninstaller($maze_smtp_db);
// Also remove the attempts table if an earlier development build created it before the schema was consolidated.
$maze_smtp_uninstaller->dropTables(['maze_smtp_attempts', 'maze_smtp_messages', 'maze_smtp_connections']);
$maze_smtp_uninstaller->removeMigrations('maze-smtp');
$maze_smtp_uninstaller->clearOptions('maze-smtp');
$maze_smtp_uninstaller->deleteWordPressOptions('maze_smtp_');
$maze_smtp_uninstaller->dropSharedTablesIfUnused();
