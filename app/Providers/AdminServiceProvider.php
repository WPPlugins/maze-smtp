<?php
/**
 * The admin screen.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Providers;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Support\ServiceProvider;
use Illuminate\MazeSmtp\WordPress\Admin\Admin;
use MazeSmtp\I18n\JsLocaleData;
use MazeSmtp\I18n\JsStringCatalog;
use MazeSmtp\Mail\Api\SesRegions;
use MazeSmtp\Mail\Transports\SmtpPresets;
use MazeSmtp\OAuth\OAuthRedirectUri;

/**
 * Registers the single MazeSMTP admin page the React app mounts into.
 *
 * @since 0.1.0
 */
class AdminServiceProvider extends ServiceProvider
{
    public const PAGE = 'maze-smtp';

    /**
     * @since 0.1.0
     */
    public function boot(): void
    {
        if (!is_admin()) {
            return;
        }

        $presets = $this->app->make(SmtpPresets::class);

        $this->app->make(Admin::class)
            ->page('MazeSMTP', self::PAGE)
            ->menuTitle('MazeSMTP')
            ->capability(RouteServiceProvider::CAPABILITY)
            ->icon('dashicons-email-alt')
            ->position(81)
            ->frontend('src/main.tsx')
            ->mountId('maze-smtp-app')
            ->props(static fn (): array => [
                'restRoot'   => esc_url_raw(rest_url(RouteServiceProvider::NAMESPACE . '/')),
                'googleRedirectUri' => OAuthRedirectUri::google(),
                'microsoftRedirectUri' => OAuthRedirectUri::microsoft(),
                // The Amazon SES API regions, and the server presets of an SMTP connection (Amazon SES and any a plugin added).
                'sesRegions' => ['api' => SesRegions::API],
                'smtpPresets' => $presets->offered(),
                'nonce'      => wp_create_nonce('wp_rest'),
                'version'    => MAZE_SMTP_VERSION,
                'apiVersion' => MAZE_SMTP_API_VERSION,
                'locale'     => determine_locale(),
                'rtl'        => is_rtl(),
                'adminEmail' => (string) get_bloginfo('admin_email'),
                'siteName'   => (string) get_bloginfo('name'),
                'timezone'   => wp_timezone_string(),
                'dateFormat' => (string) get_option('date_format'),
                'timeFormat' => (string) get_option('time_format'),
            ]);

        // The app reads its strings through wp.i18n (decision 017). The framework enqueues the Vite entry with no
        // dependencies, so add wp-i18n to that handle, and hand wp-i18n the translations WordPress already loaded for
        // this text domain, on this screen only. The data comes from the language pack, not from a per-script JSON file,
        // so the hashed build filename never matters. Runs after the framework registers the handle (priority 10).
        add_action('admin_enqueue_scripts', static function (): void {
            $screen = get_current_screen();
            if ($screen === null || !str_ends_with((string) $screen->id, self::PAGE)) {
                return;
            }
            $app     = \Illuminate\MazeSmtp\Foundation\Application::getInstance();
            $handle  = $app->pluginSlug() . '-' . self::PAGE;
            $scripts = wp_scripts();
            if (!isset($scripts->registered[$handle])) {
                return;
            }
            if (!in_array('wp-i18n', $scripts->registered[$handle]->deps, true)) {
                $scripts->registered[$handle]->deps[] = 'wp-i18n';
            }
            $translations = get_translations_for_domain(JsLocaleData::DOMAIN);
            $script       = JsLocaleData::script(JsLocaleData::build(
                $translations->entries,
                determine_locale(),
                (string) ($translations->headers['Plural-Forms'] ?? 'nplurals=2; plural=n != 1;'),
                JsStringCatalog::keys()
            ));
            if ($script !== null) {
                // On wp-i18n, not the app's handle: the framework's module-tag filter rewrites the first script of the
                // app's handle, which would turn an inline script on it into the module.
                wp_add_inline_script('wp-i18n', $script, 'after');
            }
        }, 20);

        // Keep WordPress chrome under the app's overlays, on this screen only.
        add_action('admin_enqueue_scripts', static function (): void {
            $screen = get_current_screen();
            if ($screen === null || !str_ends_with((string) $screen->id, self::PAGE)) {
                return;
            }
            wp_register_style('maze-smtp-admin-chrome', false, [], MAZE_SMTP_VERSION);
            wp_enqueue_style('maze-smtp-admin-chrome');
            wp_add_inline_style('maze-smtp-admin-chrome', '#wpadminbar{z-index:40}#adminmenuwrap,#adminmenuback{z-index:39}#wpcontent{padding-left:0}#wpbody-content{padding-bottom:0}#wpfooter{display:none}');
        });
    }
}
