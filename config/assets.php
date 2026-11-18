<?php
/**
 * Vite asset paths for the admin app (`resources/` builds into `public/build/`).
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

return [
    'vite' => [
        'build_directory' => 'public/build',
        'hot_file'        => 'public/hot',
        'react_refresh'   => true,
        'manifest'        => 'manifest.json',
    ],
];
