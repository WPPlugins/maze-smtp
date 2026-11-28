<?php
/**
 * REST routes of the Telegram alert, loaded inside the `maze-smtp/v1` group by the route provider (admins only).
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use MazeSmtp\Alerts\TelegramAlertController;

/** @var \Illuminate\MazeSmtp\Routing\Router $router */
$router->get('alerts/telegram', [TelegramAlertController::class, 'show']);
$router->put('alerts/telegram', [TelegramAlertController::class, 'update']);
$router->post('alerts/telegram/detect', [TelegramAlertController::class, 'detect']);
$router->post('alerts/telegram/test', [TelegramAlertController::class, 'test']);
