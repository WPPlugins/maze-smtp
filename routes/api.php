<?php
/**
 * REST routes, loaded inside the `maze-smtp/v1` group (auth + `manage_options`).
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use MazeSmtp\Http\Controllers\ConnectionController;
use MazeSmtp\Http\Controllers\DashboardController;
use MazeSmtp\Http\Controllers\MessageController;
use MazeSmtp\Http\Controllers\SettingsController;
use MazeSmtp\Http\Controllers\TestEmailController;

/** @var \Illuminate\MazeSmtp\Routing\Router $router */
$router->get('dashboard', [DashboardController::class, 'index']);

$router->get('messages', [MessageController::class, 'index']);
$router->post('messages/delete', [MessageController::class, 'bulkDelete']);
$router->get('messages/{id}', [MessageController::class, 'show']);
$router->delete('messages/{id}', [MessageController::class, 'destroy']);

$router->get('connections', [ConnectionController::class, 'index']);
$router->post('connections', [ConnectionController::class, 'store']);
$router->put('connections/{id}', [ConnectionController::class, 'update']);
$router->delete('connections/{id}', [ConnectionController::class, 'destroy']);

$router->get('settings', [SettingsController::class, 'show']);
$router->put('settings', [SettingsController::class, 'update']);

$router->post('test-email', [TestEmailController::class, 'send']);
