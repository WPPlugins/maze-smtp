<?php
/**
 * Sends the test email: gathers its facts, renders it, and routes the one `wp_mail()` call through a connection.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Templates;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\Connections;
use MazeSmtp\Mail\DeliveryService;
use MazeSmtp\Models\Connection;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Both the admin "Send test email" and the AI ability send through here, so the message and its log entry match.
 *
 * @since 1.2.0
 */
final class TestEmailSender
{
    /** The source label the message log shows for a test email. */
    public const SOURCE = 'maze-smtp:test';

    /** The log id of the message the last `send()` captured, or `null` when it was not captured. */
    protected ?int $capturedId = null;

    public function __construct(
        protected Connections $connections,
        protected DeliveryService $delivery,
        protected TestEmailTemplate $template,
    ) {
    }

    /**
     * The log id of the message the last `send()` on this object captured. Reporting on this id, not on the newest test
     * row, keeps two overlapping tests from reporting each other's result.
     *
     * @since 1.5.0
     */
    public function lastMessageId(): ?int
    {
        return $this->capturedId;
    }

    /**
     * Send one test email to `$to`. A connection id forces that connection, with no fallback and no retry; `0` lets
     * MazeSMTP choose the primary connection.
     *
     * @since 1.2.0
     *
     * @param string $to           The recipient address, already validated by the caller.
     * @param int    $connectionId The connection to test, or `0` for the primary connection.
     * @param string $trigger      `TestEmailFacts::TRIGGER_ADMIN` or `TestEmailFacts::TRIGGER_ABILITY`.
     * @return bool What `wp_mail()` returned.
     */
    public function send(string $to, int $connectionId, string $trigger): bool
    {
        $connection = ($connectionId > 0 ? $this->connections->find($connectionId) : null) ?? $this->connections->primary();
        $facts      = $this->facts($connection, $trigger);
        $subject    = $this->template->subject($facts);
        $plain      = $this->template->text($facts);

        // The plain-text part is set on the one PHPMailer object this call builds. The subject must match exactly, so
        // no other message in the same request is touched, and the listener is removed as soon as `wp_mail()` returns.
        $addPlainPart = static function (PHPMailer $mailer) use ($subject, $plain): void {
            if ($mailer->Subject === $subject && $mailer->AltBody === '') {
                $mailer->AltBody = $plain;
            }
        };

        $this->capturedId = null;
        $this->delivery->forceNext($connectionId > 0 ? $connectionId : null, self::SOURCE);
        add_action('phpmailer_init', $addPlainPart, 99, 1);

        try {
            $sent            = (bool) wp_mail($to, $subject, $this->template->html($facts), ['Content-Type: text/html; charset=UTF-8']);
            // Read before the finally block clears it: this is the message this call captured, not a concurrent test's.
            $this->capturedId = $this->delivery->lastCapturedId();

            return $sent;
        } finally {
            remove_action('phpmailer_init', $addPlainPart, 99);
            // Another plugin may have short-circuited wp_mail() before MazeSMTP saw it: never route a later email.
            $this->delivery->forceNext(null);
        }
    }

    /**
     * The facts for one connection, read from WordPress at this moment.
     *
     * @since 1.2.0
     */
    public function facts(Connection $connection, string $trigger): TestEmailFacts
    {
        $name = trim((string) $connection->name);

        return new TestEmailFacts(
            connectionName: $name !== '' ? $name : __('Unnamed connection', 'maze-smtp'),
            mailer: self::mailerLabel($connection),
            mode: self::modeLabel($connection),
            sender: $this->senderLabel($connection),
            siteName: wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
            siteUrl: home_url('/'),
            sentAt: (string) wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format')),
            locale: str_replace('_', '-', (string) get_locale()),
            pluginVersion: MAZE_SMTP_VERSION,
            adminUrl: admin_url('admin.php?page=maze-smtp'),
            trigger: $trigger,
        );
    }

    /**
     * The provider the connection sends through.
     *
     * @since 1.2.0
     */
    public static function mailerLabel(Connection $connection): string
    {
        return match ($connection->mailer) {
            'google'    => __('Google Workspace', 'maze-smtp'),
            'microsoft' => __('Microsoft 365', 'maze-smtp'),
            'mailgun'   => __('Mailgun', 'maze-smtp'),
            'ses'       => __('Amazon SES', 'maze-smtp'),
            'cloudflare' => __('Cloudflare Email Sending', 'maze-smtp'),
            'elastic_email' => __('Elastic Email', 'maze-smtp'),
            'brevo'     => __('Brevo', 'maze-smtp'),
            'sendlayer' => __('SendLayer', 'maze-smtp'),
            'smtp'      => __('SMTP', 'maze-smtp'),
            'php'       => __('WordPress mail', 'maze-smtp'),
            default   => (string) $connection->mailer,
        };
    }

    /**
     * How the connection sends: the Gmail API, SMTP, or the provider's API.
     *
     * @since 1.2.0
     */
    public static function modeLabel(Connection $connection): string
    {
        return match ($connection->mailer) {
            'google'    => (string) $connection->setting('mode', 'smtp') === 'api' ? __('Gmail API', 'maze-smtp') : __('SMTP', 'maze-smtp'),
            'microsoft' => __('Microsoft Graph', 'maze-smtp'),
            'mailgun'   => __('Mailgun API', 'maze-smtp'),
            'ses'       => __('Amazon SES API', 'maze-smtp'),
            'cloudflare' => __('Cloudflare API', 'maze-smtp'),
            'elastic_email' => __('Elastic Email API', 'maze-smtp'),
            'brevo'   => __('Brevo API', 'maze-smtp'),
            'sendlayer' => __('SendLayer API', 'maze-smtp'),
            'smtp'    => __('SMTP', 'maze-smtp'),
            default   => __('WordPress default', 'maze-smtp'),
        };
    }

    /**
     * The From the send uses: the connection's sender when it has one, otherwise WordPress's default. Names follow the
     * same rule: the connection's name when it has one, otherwise WordPress's default name.
     *
     * @since 1.2.0
     */
    private function senderLabel(Connection $connection): string
    {
        $email = trim((string) $connection->from_email);
        $name  = trim((string) ($connection->from_name ?? ''));

        if ($email === '') {
            $email = $this->defaultEmail();
            $name  = '';
        }

        // WordPress's own sender-name filter, applied on purpose so the preview shows the name WordPress would send with.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        $defaultName = (string) apply_filters('wp_mail_from_name', 'WordPress');
        $shownName   = $name !== '' ? $name : $defaultName;

        return $shownName . ' <' . $email . '>';
    }

    /**
     * WordPress's default From address: `wordpress@` and the site's host, without `www.`, after the `wp_mail_from` filter.
     *
     * @since 1.2.0
     */
    private function defaultEmail(): string
    {
        $host = (string) wp_parse_url(network_home_url(), PHP_URL_HOST);
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        // WordPress's own From-address filter, applied on purpose so the preview shows the address WordPress would send from.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        return (string) apply_filters('wp_mail_from', 'wordpress@' . $host);
    }
}
