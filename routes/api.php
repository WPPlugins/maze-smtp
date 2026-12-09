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
use MazeSmtp\Http\Controllers\GoogleOAuthController;
use MazeSmtp\Http\Controllers\MessageController;
use MazeSmtp\Http\Controllers\MicrosoftOAuthController;
use MazeSmtp\Http\Controllers\SettingsController;
use MazeSmtp\Http\Controllers\TestEmailController;

/** @var \Illuminate\MazeSmtp\Routing\Router $router */
$router->get('dashboard', [DashboardController::class, 'index']);
$router->post('dashboard/review/dismiss', [DashboardController::class, 'dismissReview']);

$router->get('messages', [MessageController::class, 'index']);
$router->post('messages/delete', [MessageController::class, 'bulkDelete']);
$router->get('messages/{id}', [MessageController::class, 'show']);
$router->delete('messages/{id}', [MessageController::class, 'destroy']);

$router->get('connections', [ConnectionController::class, 'index']);
$router->post('connections', [ConnectionController::class, 'store']);
$router->put('connections/{id}', [ConnectionController::class, 'update']);
// Asks a provider about the saved connection without sending email to a recipient.
$router->post('connections/{id}/check', [ConnectionController::class, 'check']);
$router->delete('connections/{id}', [ConnectionController::class, 'destroy']);

$router->get('settings', [SettingsController::class, 'show']);
$router->put('settings', [SettingsController::class, 'update']);

$router->post('test-email', [TestEmailController::class, 'send']);

$router->get('oauth/google/authorize', [GoogleOAuthController::class, 'startAuthorize']);
// Public on purpose: Google's redirect, relayed by MazeSMTP's relay, carries no login cookie. The signed state, checked
// in the action, is the proof. The route drops the group's `auth` middleware and its capability.
$router->get('oauth/google/callback', [GoogleOAuthController::class, 'callback'])
    ->withoutMiddleware('auth')
    ->permission(static fn (): bool => true);

$router->get('oauth/microsoft/authorize', [MicrosoftOAuthController::class, 'startAuthorize']);
$router->post('oauth/microsoft/check', [MicrosoftOAuthController::class, 'check']);
// Public on purpose, as the Google callback is: Microsoft's redirect, relayed by MazeSMTP's relay, carries no login cookie.
$router->get('oauth/microsoft/callback', [MicrosoftOAuthController::class, 'callback'])
    ->withoutMiddleware('auth')
    ->permission(static fn (): bool => true);
