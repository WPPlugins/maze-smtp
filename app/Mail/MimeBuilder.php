<?php
/**
 * Builds the PHPMailer object for a message exactly as core wp_mail() does.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Mirrors core `wp_mail()` (WordPress 7.1) from header parsing to `phpmailer_init`: the same `wp_mail_from`,
 * `wp_mail_from_name`, `wp_mail_content_type`, `wp_mail_charset`, `wp_mail_embed_args` and `phpmailer_init` hooks
 * run in the same order, on the shared global `$phpmailer`, so other plugins see what they would see without
 * MazeSMTP. An invalid From is retained temporarily so the selected connection can replace WordPress's default
 * sender (for example, `wordpress@localhost`) before it is validated for delivery.
 *
 * @since 0.1.0
 */
class MimeBuilder
{
    /**
     * Build the mailer for one attempt.
     *
     * @since 0.1.0
     */
    public function build(MailMessage $message): PHPMailer
    {
        $phpmailer = $this->mailer();

        $to          = $message->to;
        $subject     = $message->subject;
        $body        = $message->body;
        $attachments = $message->attachments;
        $embeds      = $message->embeds;

        $cc = $bcc = $reply_to = [];
        $headers = [];

        foreach ($message->headers as $header) {
            if (!str_contains($header, ':')) {
                if (stripos($header, 'boundary=') !== false) {
                    $parts    = preg_split('/boundary=/i', trim($header));
                    $boundary = trim(str_replace(["'", '"'], '', (string) ($parts[1] ?? '')));
                }
                continue;
            }

            [$name, $content] = explode(':', trim($header), 2);
            $name    = trim($name);
            $content = trim($content);

            switch (strtolower($name)) {
                case 'from':
                    $bracket_pos = strpos($content, '<');
                    if ($bracket_pos !== false) {
                        if ($bracket_pos > 0) {
                            $from_name = trim(str_replace('"', '', substr($content, 0, $bracket_pos)));
                        }
                        $from_email = trim(str_replace('>', '', substr($content, $bracket_pos + 1)));
                    } elseif ($content !== '') {
                        $from_email = $content;
                    }
                    break;
                case 'content-type':
                    if (str_contains($content, ';')) {
                        [$type, $charset_content] = explode(';', $content);
                        $content_type = trim($type);
                        if (stripos($charset_content, 'charset=') !== false) {
                            $charset = trim(str_replace(['charset=', '"'], '', $charset_content));
                        } elseif (stripos($charset_content, 'boundary=') !== false) {
                            $boundary = trim(str_replace(['BOUNDARY=', 'boundary=', '"'], '', $charset_content));
                            $charset  = '';
                            if (preg_match('~^multipart/(\S+)~', $content_type, $matches)) {
                                $content_type = 'multipart/' . strtolower($matches[1]) . '; boundary="' . $boundary . '"';
                            }
                        }
                    } elseif ($content !== '') {
                        $content_type = $content;
                    }
                    break;
                case 'cc':
                    $cc = array_merge($cc, explode(',', $content));
                    break;
                case 'bcc':
                    $bcc = array_merge($bcc, explode(',', $content));
                    break;
                case 'reply-to':
                    $reply_to = array_merge($reply_to, explode(',', $content));
                    break;
                default:
                    $headers[$name] = $content;
                    break;
            }
        }

        $phpmailer->clearAllRecipients();
        $phpmailer->clearAttachments();
        $phpmailer->clearCustomHeaders();
        $phpmailer->clearReplyTos();
        $phpmailer->Body    = '';
        $phpmailer->AltBody = '';
        $phpmailer->Encoding = PHPMailer::ENCODING_8BIT;

        if (!isset($from_name)) {
            $from_name = 'WordPress';
        }

        if (!isset($from_email)) {
            $sitename   = wp_parse_url(network_home_url(), PHP_URL_HOST);
            $from_email = 'wordpress@';
            if ($sitename !== null && $sitename !== false) {
                if (str_starts_with($sitename, 'www.')) {
                    $sitename = substr($sitename, 4);
                }
                $from_email .= $sitename;
            }
        }

        $from_email = apply_filters('wp_mail_from', $from_email); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own mail hook, run as core's wp_mail() runs it.
        $from_name  = apply_filters('wp_mail_from_name', $from_name); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own mail hook, run as core's wp_mail() runs it.

        try {
            $phpmailer->setFrom((string) $from_email, (string) $from_name, false);
        } catch (PHPMailerException) {
            // A connection can replace WordPress's default From, which may be invalid on local hosts such as
            // `localhost`. Keep the requested value for routing and let SenderIdentity repair it before delivery.
            // If no connection can repair it, the lifecycle precheck reports the invalid sender as content rejected.
            $phpmailer->From     = (string) $from_email;
            $phpmailer->FromName = (string) $from_name;
        }

        $phpmailer->Subject = $subject;
        $phpmailer->Body    = $body;

        foreach (['to' => $to, 'cc' => $cc, 'bcc' => $bcc, 'reply_to' => $reply_to] as $address_header => $addresses) {
            foreach ($addresses as $address) {
                try {
                    $recipient_name = '';
                    if (preg_match('/(.*)<(.+)>/', $address, $matches) && count($matches) === 3) {
                        $recipient_name = $matches[1];
                        $address        = $matches[2];
                    }
                    match ($address_header) {
                        'to'       => $phpmailer->addAddress($address, $recipient_name),
                        'cc'       => $phpmailer->addCC($address, $recipient_name),
                        'bcc'      => $phpmailer->addBCC($address, $recipient_name),
                        'reply_to' => $phpmailer->addReplyTo($address, $recipient_name),
                    };
                } catch (PHPMailerException) {
                    continue;
                }
            }
        }

        $phpmailer->isMail();

        if (!isset($content_type)) {
            $content_type = 'text/plain';
        }
        $content_type = apply_filters('wp_mail_content_type', $content_type); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own mail hook, run as core's wp_mail() runs it.
        $phpmailer->ContentType = $content_type;
        if ($content_type === 'text/html') {
            $phpmailer->isHTML(true);
        }

        if (!isset($charset)) {
            $charset = get_bloginfo('charset');
        }
        $phpmailer->CharSet = apply_filters('wp_mail_charset', $charset); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own mail hook, run as core's wp_mail() runs it.

        foreach ($headers as $name => $content) {
            if (!in_array($name, ['MIME-Version', 'X-Mailer'], true)) {
                try {
                    $phpmailer->addCustomHeader(sprintf('%1$s: %2$s', $name, $content));
                } catch (PHPMailerException) {
                    continue;
                }
            }
        }

        foreach ($attachments as $filename => $attachment) {
            try {
                $phpmailer->addAttachment($attachment, is_string($filename) ? $filename : '');
            } catch (PHPMailerException) {
                continue;
            }
        }

        foreach ($embeds as $key => $embed_path) {
            $embed_args = apply_filters('wp_mail_embed_args', [ // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own mail hook, run as core's wp_mail() runs it.
                'path'        => $embed_path,
                'cid'         => (string) $key,
                'name'        => basename($embed_path),
                'encoding'    => 'base64',
                'type'        => '',
                'disposition' => 'inline',
            ]);
            try {
                $phpmailer->addEmbeddedImage(
                    $embed_args['path'],
                    $embed_args['cid'],
                    $embed_args['name'],
                    $embed_args['encoding'],
                    $embed_args['type'],
                    $embed_args['disposition']
                );
            } catch (PHPMailerException) {
                continue;
            }
        }

        do_action_ref_array('phpmailer_init', [&$phpmailer]); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own mail hook, run as core's wp_mail() runs it.

        return $phpmailer;
    }

    /**
     * The shared global mailer, created the way core creates it when it is missing.
     *
     * @since 0.1.0
     */
    protected function mailer(): PHPMailer
    {
        global $phpmailer;

        if (!($phpmailer instanceof PHPMailer)) {
            require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
            require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
            require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';

            // WP_PHPMailer (WordPress 6.8+) translates PHPMailer's error strings.
            if (is_readable(ABSPATH . WPINC . '/class-wp-phpmailer.php')) {
                require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';
            }
            $phpmailer = class_exists('WP_PHPMailer') ? new \WP_PHPMailer(true) : new PHPMailer(true);
            $phpmailer::$validator = static fn ($email): bool => (bool) is_email($email);
        }

        // A previous attempt in this request may have left SMTP or debug settings behind.
        $phpmailer->SMTPDebug   = 0;
        $phpmailer->Debugoutput = 'echo';
        $phpmailer->Sender      = '';
        $phpmailer->MessageID   = '';
        $phpmailer->MessageDate = '';

        return $phpmailer;
    }
}
