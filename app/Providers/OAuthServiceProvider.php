<?php
/**
 * Google sign-in: the HTTP client and the token refresh schedule.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Providers;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Console\Scheduling\Schedule;
use Illuminate\MazeSmtp\Support\ServiceProvider;
use MazeSmtp\Alerts\SignInAlert;
use MazeSmtp\Alerts\TelegramSignInAlert;
use MazeSmtp\OAuth\GoogleRefreshJob;
use MazeSmtp\Support\Http\HttpClient;
use MazeSmtp\Support\Http\WordPressHttpClient;

/**
 * Binds the outgoing HTTP client and refreshes Google access tokens every minute. A refresh does nothing unless a
 * token is due (within five minutes of expiring), so the minute tick stays cheap.
 *
 * @since 1.2.0
 */
class OAuthServiceProvider extends ServiceProvider
{
    /**
     * @since 1.2.0
     */
    public function register(): void
    {
        $this->app->singleton(HttpClient::class, WordPressHttpClient::class);
        // The one alert Free sends (ADR 009) is delivered by the alert channel bound here.
        $this->app->singleton(SignInAlert::class, TelegramSignInAlert::class);
    }

    /**
     * @since 1.2.0
     */
    public function boot(): void
    {
        $app      = $this->app;
        $schedule = $this->app->make(Schedule::class);

        $schedule->call(static function () use ($app): void {
            $app->make(GoogleRefreshJob::class)->run();
        })->everyMinute()->withoutOverlapping('google-refresh');
    }
}
