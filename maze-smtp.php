<?php
/**
 * Plugin Name:       MazeSMTP
 * Description:       Reliable WordPress email through PHP mail, SMTP, Mailgun, Google Workspace or Microsoft 365, with a full delivery log, automatic retries and a fallback connection.
 * Version:           1.3.0
 * Author:            MazeWP
 * Text Domain:       maze-smtp
 * Requires PHP:      8.1
 * Requires at least: 6.0
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

define('MAZE_SMTP_VERSION', '1.3.0');
define('MAZE_SMTP_FILE', __FILE__);
define('MAZE_SMTP_PATH', plugin_dir_path(__FILE__));

/*
 * Version of the public extension surface (hooks, events, REST) that add-ons can rely on. It changes only when that
 * surface changes, independently of the plugin version.
 */
define('MAZE_SMTP_API_VERSION', 1);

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
    add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p>';
        echo esc_html__('MazeSMTP could not load its framework. Upload a complete plugin package including lib/Illuminate/MazeWP/.', 'maze-smtp');
        echo '</p></div>';
    });

    return;
}

// The framework (namespace Illuminate\MazeSmtp\) and the plugin's own classes (MazeSmtp\).
require_once $maze_smtp_framework;
require_once __DIR__ . '/includes/autoload.php';

$maze_smtp = new MazeSmtp\Plugin(__FILE__);

if (!function_exists('maze_smtp')) {
    /**
     * The plugin instance: the single global entry point for add-ons and third-party code.
     *
     * @since 0.1.0
     *
     * @return \MazeSmtp\Plugin
     */
    function maze_smtp(): \MazeSmtp\Plugin {
        global $maze_smtp;

        return $maze_smtp;
    }
}

$GLOBALS['maze_smtp'] = $maze_smtp;
$maze_smtp->boot();
