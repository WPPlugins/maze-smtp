<?php
/**
 * Application-level bindings and the public hook catalogue.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Providers;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Cache\DatabaseLock;
use Illuminate\MazeSmtp\Database\ConnectionInterface;
use Illuminate\MazeSmtp\Support\ServiceProvider;
use Illuminate\MazeSmtp\WordPress\Hooks\HookRegistry;
use Illuminate\MazeSmtp\WordPress\Settings\SettingsRepository;
use MazeSmtp\Repositories\ConnectionRepository;
use MazeSmtp\Support\RetiredRecords;
use MazeSmtp\Support\Settings;

/**
 * Binds the settings and declares every action and filter MazeSMTP offers to other code.
 *
 * @since 0.1.0
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * @since 0.1.0
     */
    public function register(): void
    {
        $this->app->singleton(Settings::class);
        $this->app->singleton(ConnectionRepository::class, function ($app): ConnectionRepository {
            return new ConnectionRepository(
                $app->make(SettingsRepository::class),
                new DatabaseLock($app->make(ConnectionInterface::class), 'maze-smtp')
            );
        });
    }

    /**
     * @since 0.1.0
     */
    public function boot(): void
    {
        $hooks = $this->app->make(HookRegistry::class);
        $since = '0.1.0';

        // The public surface is deliberately small. More hooks arrive only with a need and a test.
        // The server presets filter arrived in 1.4.0, on the owner's order, so a plugin can offer its own SMTP servers.
        $hooks->action('maze_smtp_loaded', 'Fires once MazeSMTP has booted; add-ons attach here and read MAZE_SMTP_API_VERSION.', ['api_version' => 'int'], 'maze-smtp', $since);
        $hooks->action('maze_smtp_message_sent', 'Fires when a message was accepted by its connection, on the first attempt or a retry.', ['message_id' => 'int', 'summary' => 'array'], 'maze-smtp', $since);
        $hooks->action('maze_smtp_message_failed', 'Fires once when a message failed for good: retries exhausted or a permanent failure.', ['message_id' => 'int', 'summary' => 'array'], 'maze-smtp', $since);
        $hooks->filter('maze_smtp_connection', 'Filters the id of the connection a message is sent through first; an unavailable id is ignored.', ['connection_id' => 'int', 'atts' => 'array', 'from' => 'string'], 'maze-smtp', $since);
        $hooks->filter('maze_smtp_redact', 'Filters a message body after known secrets were masked, before it is logged.', ['redacted' => 'string', 'original' => 'string'], 'maze-smtp', $since);
        $hooks->filter('maze_smtp_server_presets', 'Filters the servers an SMTP connection can choose from. Receives the list of presets (Amazon SES is one) and returns it with yours added: each names an id, a label, and a host or a host pattern with regions. See docs/smtp-presets.md.', ['presets' => 'array'], 'maze-smtp', '1.4.0');
        $hooks->filter('maze_smtp_brevo_allowed_headers', 'Receives and returns a list of opt-in custom email header names for Brevo API sends. The initial list is empty. See docs/brevo-setup.md.', ['names' => 'array'], 'maze-smtp', '1.5.0');
        $hooks->filter('maze_smtp_sendlayer_allowed_headers', 'Receives and returns a list of opt-in custom email header names for SendLayer API sends. The initial list is empty. See docs/sendlayer-setup.md.', ['names' => 'array'], 'maze-smtp', '1.5.0');

        add_action('plugins_loaded', static function (): void {
            do_action('maze_smtp_loaded', MAZE_SMTP_API_VERSION);
        }, 20);

        // After an upgrade, the first admin request deletes the record of the retired alert once (decision 012).
        $app = $this->app;
        add_action('admin_init', static function () use ($app): void {
            RetiredRecords::clearOnce($app->make(SettingsRepository::class));
        });
    }
}
