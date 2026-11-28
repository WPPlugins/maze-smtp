<?php
/**
 * The facts the test email shows, gathered once before the send.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Templates;

defined('ABSPATH') || exit;

/**
 * Plain values only: the template escapes them and decides what to show. No credentials, tokens or account addresses
 * belong here.
 *
 * @since 1.2.0
 */
final class TestEmailFacts
{
    /** The admin "Send test email" action. */
    public const TRIGGER_ADMIN = 'admin';

    /** The AI ability "Send a test email". */
    public const TRIGGER_ABILITY = 'ability';

    /**
     * @param string $connectionName The connection's name as saved.
     * @param string $mailer         The provider, for example "Google Workspace".
     * @param string $mode           How the message leaves the site, for example "Gmail API".
     * @param string $sender         The From address the send uses, as "Name <address>".
     * @param string $siteName       The site's title, decoded.
     * @param string $siteUrl        The site's home address.
     * @param string $sentAt         The send time in the site's date and time format.
     * @param string $locale         The site language as a language tag, for example "en-US".
     * @param string $pluginVersion The plugin version shown in the details.
     * @param string $adminUrl       The admin screen the button opens.
     * @param string $trigger        `TRIGGER_ADMIN` or `TRIGGER_ABILITY`.
     */
    public function __construct(
        public readonly string $connectionName,
        public readonly string $mailer,
        public readonly string $mode,
        public readonly string $sender,
        public readonly string $siteName,
        public readonly string $siteUrl,
        public readonly string $sentAt,
        public readonly string $locale,
        public readonly string $pluginVersion,
        public readonly string $adminUrl,
        public readonly string $trigger,
    ) {
    }
}
