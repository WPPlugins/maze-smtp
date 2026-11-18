<?php
/**
 * Names the code that called wp_mail().
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

/**
 * Walks the call stack to the first file in a plugin or theme other than MazeSMTP.
 *
 * @since 0.1.0
 */
class SourceDetector
{
    /**
     * `plugin:<folder>`, `mu-plugin:<file>`, `theme:<folder>` or `core`.
     *
     * @since 0.1.0
     */
    public function detect(): string
    {
        $own     = $this->normalise(dirname(MAZE_SMTP_FILE)) . '/';
        $plugins = $this->normalise(WP_PLUGIN_DIR) . '/';
        $mu      = defined('WPMU_PLUGIN_DIR') ? $this->normalise(WPMU_PLUGIN_DIR) . '/' : null;
        $themes  = $this->normalise(get_theme_root()) . '/';

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- names the plugin or theme that called wp_mail() for the log; file paths only, no arguments.
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $file = isset($frame['file']) ? $this->normalise($frame['file']) : '';
            if ($file === '' || str_starts_with($file, $own)) {
                continue;
            }

            foreach (['plugin' => $plugins, 'mu-plugin' => $mu, 'theme' => $themes] as $type => $root) {
                if ($root !== null && str_starts_with($file, $root)) {
                    $relative = substr($file, strlen($root));

                    return $type . ':' . strtok($relative, '/');
                }
            }
        }

        return 'core';
    }

    protected function normalise(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
