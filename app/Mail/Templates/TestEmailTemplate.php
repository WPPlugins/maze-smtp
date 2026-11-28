<?php
/**
 * Renders the test email: its subject, its HTML and its plain-text part.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Templates;

defined('ABSPATH') || exit;

/**
 * Table-based HTML with inline styles, filled by PHP at send time. Every value is escaped for its position before it
 * is placed in the skeleton, so the skeleton itself holds no user data.
 *
 * @since 1.2.0
 */
final class TestEmailTemplate
{
    /** The connection name is cut to this many characters in the subject. */
    private const SUBJECT_NAME_LIMIT = 40;

    /**
     * Table-based skeleton. Each `{{token}}` is replaced by an escaped value or a palette colour in `tokens()`.
     */
    private const HTML = <<<'HTML'
<!doctype html>
<html lang="{{lang}}" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="x-apple-disable-message-reformatting">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>{{subject}}</title>
<!--[if mso]><noscript><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml></noscript><![endif]-->
</head>
<body style="margin:0;padding:0;background:{{canvas}};">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">{{preheader}}</div>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="{{canvas}}">
<tr><td align="center" style="padding:28px 12px 32px;">
<table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" style="max-width:600px;width:100%;">
<tr><td style="padding:0 4px 18px;font-family:{{font}};font-size:22px;line-height:28px;font-weight:bold;letter-spacing:-0.4px;color:{{ink}};">Maze<span style="color:{{teal}};">SMTP</span></td></tr>
<tr><td bgcolor="{{white}}" style="padding:36px 36px 32px;border:1px solid {{line}};border-radius:12px;">
<h1 style="margin:0 0 8px;font-family:{{font}};font-size:34px;line-height:40px;font-weight:bold;color:{{ink}};">{{heading}}</h1>
<p style="margin:0;font-family:{{font}};font-size:16px;line-height:24px;color:{{body}};">{{intro}}</p>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-top:28px;">
<tr>
<td width="28" height="28" align="center" bgcolor="{{teal}}" style="width:28px;height:28px;border-radius:14px;font-family:{{font}};font-size:15px;line-height:28px;font-weight:bold;color:{{white}};">&#10003;</td>
<td valign="middle" style="height:28px;font-size:0;line-height:0;"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"><tr><td height="3" bgcolor="{{route}}" style="height:3px;font-size:0;line-height:0;">&nbsp;</td></tr></table></td>
<td width="28" height="28" align="center" bgcolor="{{teal}}" style="width:28px;height:28px;border-radius:14px;font-family:{{font}};font-size:15px;line-height:28px;font-weight:bold;color:{{white}};">&#10003;</td>
</tr>
</table>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-top:12px;">
<tr>
<td width="50%" align="left" valign="top" style="width:50%;padding-right:12px;font-family:{{font}};font-size:14px;line-height:20px;font-weight:bold;color:{{ink}};">{{step_one}}<br><span style="font-weight:normal;font-size:13px;line-height:20px;color:{{muted}};">{{step_one_detail}}</span></td>
<td width="50%" align="right" valign="top" style="width:50%;padding-left:12px;font-family:{{font}};font-size:14px;line-height:20px;font-weight:bold;color:{{ink}};">{{step_two}}<br><span style="font-weight:normal;font-size:13px;line-height:20px;color:{{muted}};">{{step_two_detail}}</span></td>
</tr>
</table>
<h2 style="margin:32px 0 12px;font-family:{{font}};font-size:15px;line-height:22px;font-weight:bold;color:{{ink}};">{{details_heading}}</h2>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="{{canvas}}" style="border:1px solid {{line}};border-radius:10px;">
<tr>
<td width="50%" valign="top" style="padding:14px 18px;border-bottom:1px solid {{line}};font-family:{{font}};">
<div style="font-size:11px;line-height:16px;font-weight:bold;letter-spacing:0.8px;text-transform:uppercase;color:{{muted}};">{{connection_label}}</div>
<div style="margin-top:4px;font-size:15px;line-height:21px;color:{{ink}};">{{connection_value}}</div>
</td>
<td width="50%" valign="top" style="padding:14px 18px;border-bottom:1px solid {{line}};font-family:{{font}};">
<div style="font-size:11px;line-height:16px;font-weight:bold;letter-spacing:0.8px;text-transform:uppercase;color:{{muted}};">{{mailer_label}}</div>
<div style="margin-top:4px;font-size:15px;line-height:21px;color:{{ink}};">{{mailer_value}}</div>
</td>
</tr>
<tr>
<td colspan="2" valign="top" style="padding:14px 18px;border-bottom:1px solid {{line}};font-family:{{font}};">
<div style="font-size:11px;line-height:16px;font-weight:bold;letter-spacing:0.8px;text-transform:uppercase;color:{{muted}};">{{sender_label}}</div>
<div style="margin-top:4px;font-size:15px;line-height:21px;color:{{ink}};">{{sender_value}}</div>
</td>
</tr>
<tr>
<td width="50%" valign="top" style="padding:14px 18px;font-family:{{font}};">
<div style="font-size:11px;line-height:16px;font-weight:bold;letter-spacing:0.8px;text-transform:uppercase;color:{{muted}};">{{site_label}}</div>
<div style="margin-top:4px;font-size:15px;line-height:21px;color:{{ink}};">{{site_value}}</div>
</td>
<td width="50%" valign="top" style="padding:14px 18px;font-family:{{font}};">
<div style="font-size:11px;line-height:16px;font-weight:bold;letter-spacing:0.8px;text-transform:uppercase;color:{{muted}};">{{plugin_label}}</div>
<div style="margin-top:4px;font-size:15px;line-height:21px;color:{{ink}};">{{plugin_value}}</div>
</td>
</tr>
</table>
<p style="margin:20px 0 0;font-family:{{font}};font-size:13px;line-height:20px;color:{{muted}};">{{note}}</p>
<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin-top:24px;">
<tr><td bgcolor="{{body}}" style="border-radius:6px;padding:12px 22px;font-family:{{font}};font-size:14px;line-height:20px;font-weight:bold;"><a href="{{button_url}}" style="color:{{white}};text-decoration:none;">{{button_label}}</a></td></tr>
</table>
<p style="margin:28px 0 0;font-family:{{font}};font-size:15px;line-height:24px;color:{{body}};">{{regards}}<br><strong style="color:{{ink}};">{{sign_off}}</strong></p>
</td></tr>
<tr><td style="padding:18px 4px 0;font-family:{{font}};font-size:12px;line-height:18px;color:{{muted}};">{{footer}}</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
HTML;

    /**
     * The subject: "It works! MazeSMTP test via {connection} on {site}". The connection name is one line, cut to
     * 40 characters, so a long name cannot push the site name out of view.
     *
     * @since 1.2.0
     */
    public function subject(TestEmailFacts $facts): string
    {
        return sprintf(
            /* translators: 1: connection name, 2: site name. */
            __('It works! MazeSMTP test via %1$s on %2$s', 'maze-smtp'),
            $this->limit($this->oneLine($facts->connectionName), self::SUBJECT_NAME_LIMIT),
            $this->oneLine($facts->siteName)
        );
    }

    /**
     * The HTML part, with every value escaped for its position.
     *
     * @since 1.2.0
     */
    public function html(TestEmailFacts $facts): string
    {
        return strtr(self::HTML, $this->tokens($facts));
    }

    /**
     * The plain-text part, carrying the same facts as the HTML.
     *
     * @since 1.2.0
     */
    public function text(TestEmailFacts $facts): string
    {
        $site       = $this->oneLine($facts->siteName);
        $connection = $this->oneLine($facts->connectionName);

        return implode("\n", [
            __('It works!', 'maze-smtp'),
            '',
            sprintf(
                /* translators: 1: connection name, 2: site name. */
                __('This test was sent through the “%1$s” connection on %2$s.', 'maze-smtp'),
                $connection,
                $site
            ),
            '',
            __('Connection configured', 'maze-smtp') . ': ' . $this->stepDetail($facts),
            __('Test email sent', 'maze-smtp') . ': ' . $facts->sentAt,
            '',
            __('About this connection', 'maze-smtp'),
            __('Connection', 'maze-smtp') . ': ' . $connection,
            __('Mailer', 'maze-smtp') . ': ' . $facts->mode,
            __('Sender', 'maze-smtp') . ': ' . $this->oneLine($facts->sender),
            __('Site', 'maze-smtp') . ': ' . $facts->siteUrl,
            __('Plugin', 'maze-smtp') . ': MazeSMTP ' . $facts->pluginVersion,
            '',
            __('This receipt shows this mailbox received the test. It does not promise inbox placement for later mail.', 'maze-smtp'),
            '',
            __('Open MazeSMTP', 'maze-smtp') . ': ' . $facts->adminUrl,
            '',
            __('Regards,', 'maze-smtp'),
            __('MazeTeam', 'maze-smtp'),
            '',
            $this->footer($facts),
        ]);
    }

    /**
     * Every token of the skeleton, mapped to its escaped value.
     *
     * @return array<string, string>
     */
    private function tokens(TestEmailFacts $facts): array
    {
        $site       = $this->oneLine($facts->siteName);
        $connection = $this->oneLine($facts->connectionName);

        return [
            '{{lang}}'              => esc_attr($facts->locale),
            '{{subject}}'           => esc_html($this->subject($facts)),
            '{{preheader}}'         => esc_html(sprintf(
                /* translators: %s: connection name. */
                __('This test email was sent through the “%s” connection.', 'maze-smtp'),
                $connection
            )),
            '{{heading}}'           => esc_html(__('It works!', 'maze-smtp')),
            '{{intro}}'             => esc_html(sprintf(
                /* translators: 1: connection name, 2: site name. */
                __('This test was sent through the “%1$s” connection on %2$s.', 'maze-smtp'),
                $connection,
                $site
            )),
            '{{step_one}}'          => esc_html(__('Connection configured', 'maze-smtp')),
            '{{step_one_detail}}'   => esc_html($this->stepDetail($facts)),
            '{{step_two}}'          => esc_html(__('Test email sent', 'maze-smtp')),
            '{{step_two_detail}}'   => esc_html($facts->sentAt),
            '{{details_heading}}'   => esc_html(__('About this connection', 'maze-smtp')),
            '{{connection_label}}'  => esc_html(__('Connection', 'maze-smtp')),
            '{{connection_value}}'  => esc_html($connection),
            '{{mailer_label}}'      => esc_html(__('Mailer', 'maze-smtp')),
            '{{mailer_value}}'      => esc_html($facts->mode),
            '{{sender_label}}'      => esc_html(__('Sender', 'maze-smtp')),
            '{{sender_value}}'      => esc_html($this->oneLine($facts->sender)),
            '{{site_label}}'        => esc_html(__('Site', 'maze-smtp')),
            '{{site_value}}'        => esc_html($facts->siteUrl),
            '{{plugin_label}}'      => esc_html(__('Plugin', 'maze-smtp')),
            '{{plugin_value}}'      => esc_html('MazeSMTP ' . $facts->pluginVersion),
            '{{note}}'              => esc_html(__('This receipt shows this mailbox received the test. It does not promise inbox placement for later mail.', 'maze-smtp')),
            '{{button_url}}'        => esc_url($facts->adminUrl),
            '{{button_label}}'      => esc_html(__('Open MazeSMTP', 'maze-smtp')),
            '{{regards}}'           => esc_html(__('Regards,', 'maze-smtp')),
            '{{sign_off}}'          => esc_html(__('MazeTeam', 'maze-smtp')),
            '{{footer}}'            => esc_html($this->footer($facts)),
            '{{canvas}}'            => EmailPalette::CANVAS,
            '{{white}}'             => EmailPalette::WHITE,
            '{{line}}'              => EmailPalette::LINE,
            '{{ink}}'               => EmailPalette::INK,
            '{{body}}'              => EmailPalette::BODY,
            '{{muted}}'             => EmailPalette::MUTED,
            '{{teal}}'              => EmailPalette::TEAL,
            '{{route}}'             => EmailPalette::ROUTE,
            '{{font}}'              => esc_attr(EmailPalette::FONT),
        ];
    }

    /**
     * "Google Workspace · Gmail API", or the mailer alone when the two are the same word.
     */
    private function stepDetail(TestEmailFacts $facts): string
    {
        return $facts->mailer === $facts->mode ? $facts->mailer : $facts->mailer . ' · ' . $facts->mode;
    }

    /**
     * The sentence that names the trigger, as the plugin has always worded it.
     */
    private function footer(TestEmailFacts $facts): string
    {
        $site = $this->oneLine($facts->siteName);

        if ($facts->trigger === TestEmailFacts::TRIGGER_ABILITY) {
            return sprintf(
                /* translators: %s: site name. */
                __('This test email was sent by a MazeSMTP ability on %s.', 'maze-smtp'),
                $site
            );
        }

        return sprintf(
            /* translators: %s: site name. */
            __('This test email was sent by MazeSMTP on %s.', 'maze-smtp'),
            $site
        );
    }

    /**
     * One line: control characters, including line breaks, become spaces, and the ends are trimmed.
     */
    private function oneLine(string $value): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));
    }

    /**
     * Cut to a character limit, with an ellipsis when something was removed.
     */
    private function limit(string $value, int $limit): string
    {
        if (mb_strlen($value) <= $limit) {
            return $value;
        }

        return rtrim(mb_substr($value, 0, $limit - 1)) . '…';
    }
}
