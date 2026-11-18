<?php
/**
 * Application configuration: the plugin's identifiers in one place (ADR 005).
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

return [
    'name'           => 'MazeSMTP',
    'slug'           => 'maze-smtp',
    'prefix'         => 'maze_smtp',
    'rest_namespace' => 'maze-smtp/v1',
    'admin_page'     => 'maze-smtp',
    'capability'     => 'manage_options',
];
