<?php
/**
 * The delivery engine.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Providers;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Console\Scheduling\Schedule;
use Illuminate\MazeSmtp\Support\ServiceProvider;
use MazeSmtp\Logs\MessageLog;
use MazeSmtp\Mail\Connections;
use MazeSmtp\Mail\DeliveryService;
use MazeSmtp\Mail\Interceptor;
use MazeSmtp\Mail\RetryWorker;
use MazeSmtp\Mail\Routing\DefaultRouter;
use MazeSmtp\Mail\Routing\Router;
use MazeSmtp\Mail\AttemptContext;
use MazeSmtp\Mail\Transports\CloudflareTransport;
use MazeSmtp\Mail\Transports\ElasticEmailTransport;
use MazeSmtp\Mail\Transports\BrevoTransport;
use MazeSmtp\Mail\Transports\SendLayerTransport;
use MazeSmtp\Mail\Transports\SesTransport;
use MazeSmtp\Mail\SenderIdentity;
use MazeSmtp\Mail\Transports\GoogleTransport;
use MazeSmtp\Mail\Transports\MailgunTransport;
use MazeSmtp\Mail\Transports\MicrosoftTransport;
use MazeSmtp\Mail\Transports\PhpMailTransport;
use MazeSmtp\Mail\Transports\SmtpPresets;
use MazeSmtp\Mail\Transports\SmtpTransport;
use MazeSmtp\Mail\Transports\TransportRegistry;
use MazeSmtp\Support\Secrets;

/**
 * Takes over `wp_mail()`, runs the deferred retries every minute and prunes the log daily.
 *
 * @since 0.1.0
 */
class MailServiceProvider extends ServiceProvider
{
    /**
     * @since 0.1.0
     */
    public function register(): void
    {
        $this->app->singleton(Secrets::class);
        $this->app->singleton(TransportRegistry::class, static fn ($app): TransportRegistry => new TransportRegistry([
            new PhpMailTransport(),
            new SmtpTransport($app->make(Secrets::class), $app->make(SmtpPresets::class)),
            new MailgunTransport($app->make(Secrets::class)),
            $app->make(GoogleTransport::class),
            $app->make(MicrosoftTransport::class),
            $app->make(SesTransport::class),
            $app->make(CloudflareTransport::class),
            $app->make(ElasticEmailTransport::class),
            $app->make(BrevoTransport::class),
            $app->make(SendLayerTransport::class),
        ]));
        // One context for the delivery service and the transports: the message of the running attempt is shared.
        $this->app->singleton(AttemptContext::class);
        $this->app->singleton(Connections::class);
        // The routing policy; an add-on replaces it by binding its own Router (see Routing\Router).
        $this->app->singleton(Router::class, static fn ($app): Router => $app->make(DefaultRouter::class));
        $this->app->singleton(SenderIdentity::class);
        $this->app->singleton(DeliveryService::class);
        $this->app->singleton(RetryWorker::class);
        $this->app->singleton(MessageLog::class);
    }

    /**
     * @since 0.1.0
     */
    public function boot(): void
    {
        $this->app->make(Interceptor::class)->register();

        $app      = $this->app;
        $schedule = $this->app->make(Schedule::class);

        $schedule->call(static function () use ($app): void {
            $app->make(RetryWorker::class)->run();
        })->everyMinute()->withoutOverlapping('retries');

        $schedule->call(static function () use ($app): void {
            $app->make(MessageLog::class)->prune();
        })->dailyAt(3, 17)->withoutOverlapping('prune');
    }
}
