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
     * @param list<string>|null $missingAttachments Requested regular filenames PHPMailer could not register.
     * @since 0.1.0
     */
    public function build(MailMessage $message, ?array &$missingAttachments = null): PHPMailer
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
            $name = is_string($filename) ? $filename : '';
            try {
                if ($phpmailer->addAttachment($attachment, $name)) {
                    continue;
                }
            } catch (PHPMailerException) {
                // WordPress skips an attachment it cannot add and still calls phpmailer_init.
            }
            if ($missingAttachments !== null) {
                $missingAttachments[] = $name !== '' ? $name : basename($attachment);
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

        $registered = $missingAttachments ? $this->attachmentCounts($phpmailer) : [];
        do_action_ref_array('phpmailer_init', [&$phpmailer]); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own mail hook, run as core's wp_mail() runs it.

        if ($missingAttachments) {
            $after = $this->attachmentCounts($phpmailer);
            $unreplaced = [];
            foreach ($missingAttachments as $name) {
                $count = $after[$name] ?? 0;
                if ($count > ($registered[$name] ?? 0)) {
                    $after[$name] = $count - 1;
                } else {
                    $unreplaced[] = $name;
                }
            }
            $missingAttachments = $unreplaced;
        }

        return $phpmailer;
    }

    /**
     * The built message as a copy a later attempt can send without running the hooks again: the envelope, the content,
     * the custom headers, and each attachment and inline image as bytes. Settings a `phpmailer_init` listener sets beyond
     * these fields are not part of the copy (see {@see self::restore()}).
     *
     * @since 1.5.0
     * @return array<string, mixed>
     * @throws BuildException When an attachment file cannot be read, so the copy would be incomplete.
     */
    public function snapshot(PHPMailer $mailer): array
    {
        $attachments = [];
        foreach ($mailer->getAttachments() as $attachment) {
            $path = (string) $attachment[0];
            $data = (bool) $attachment[5] ? $path : (is_readable($path) ? file_get_contents($path) : false);
            if ($data === false) {
                throw new BuildException(FailureClass::AttachmentMissing, sprintf('The attachment %s could not be read, so the message was not sent.', basename((string) $attachment[1]))); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text is for the plugin log; renderers escape it at the output boundary.
            }

            $attachments[] = [
                'data'        => base64_encode($data),
                'filename'    => (string) $attachment[1],
                'name'        => (string) $attachment[2],
                'encoding'    => (string) $attachment[3],
                'type'        => (string) $attachment[4],
                'disposition' => (string) $attachment[6],
                'cid'         => $attachment[6] === 'inline' ? (string) $attachment[7] : '',
            ];
        }

        return [
            'from'         => ['address' => (string) $mailer->From, 'name' => (string) $mailer->FromName],
            'to'           => $this->pairs($mailer->getToAddresses(true)),
            'cc'           => $this->pairs($mailer->getCcAddresses(true)),
            'bcc'          => $this->pairs($mailer->getBccAddresses(true)),
            'reply_to'     => $this->pairs($mailer->getReplyToAddresses(true)),
            'subject'      => (string) $mailer->Subject,
            'body'         => (string) $mailer->Body,
            'alt_body'     => (string) $mailer->AltBody,
            'content_type' => (string) $mailer->ContentType,
            'charset'      => (string) $mailer->CharSet,
            'headers'      => array_values(array_map(static fn (array $header): array => [(string) $header[0], (string) $header[1]], $mailer->getCustomHeaders())),
            'attachments'  => $attachments,
        ];
    }

    /**
     * Rebuild the mailer from a copy made by {@see self::snapshot()}. No hook runs: the copy is what the first attempt
     * built, so a listener that has since been removed, or that would now change the message, does not alter a retry.
     * Settings a listener set beyond the copied fields are not restored.
     *
     * @since 1.5.0
     * @param array<string, mixed> $snapshot
     * @throws BuildException When the stored copy cannot be read back.
     */
    public function restore(array $snapshot): PHPMailer
    {
        $phpmailer = $this->mailer();

        $phpmailer->clearAllRecipients();
        $phpmailer->clearAttachments();
        $phpmailer->clearCustomHeaders();
        $phpmailer->clearReplyTos();

        $from = is_array($snapshot['from'] ?? null) ? $snapshot['from'] : [];
        $fromAddress = (string) ($from['address'] ?? '');
        $fromName    = (string) ($from['name'] ?? '');
        try {
            $phpmailer->setFrom($fromAddress, $fromName, false);
        } catch (PHPMailerException) {
            // Same as build(): an invalid sender is kept, and the connection's identity repairs it before delivery.
            $phpmailer->From     = $fromAddress;
            $phpmailer->FromName = $fromName;
        }

        $phpmailer->Subject  = (string) ($snapshot['subject'] ?? '');
        $phpmailer->Body     = (string) ($snapshot['body'] ?? '');
        $phpmailer->AltBody  = (string) ($snapshot['alt_body'] ?? '');
        $phpmailer->Encoding = PHPMailer::ENCODING_8BIT;
        $phpmailer->isMail();

        $phpmailer->ContentType = (string) ($snapshot['content_type'] ?? 'text/plain');
        if ($phpmailer->ContentType === 'text/html') {
            $phpmailer->isHTML(true);
        }
        $phpmailer->CharSet = (string) ($snapshot['charset'] ?? 'UTF-8');

        $addresses = [
            'to'       => $phpmailer->addAddress(...),
            'cc'       => $phpmailer->addCC(...),
            'bcc'      => $phpmailer->addBCC(...),
            'reply_to' => $phpmailer->addReplyTo(...),
        ];
        foreach ($addresses as $key => $addAddress) {
            foreach (is_array($snapshot[$key] ?? null) ? $snapshot[$key] : [] as $pair) {
                try {
                    $addAddress((string) $pair[0], (string) $pair[1]);
                } catch (PHPMailerException) {
                    continue;
                }
            }
        }

        foreach (is_array($snapshot['headers'] ?? null) ? $snapshot['headers'] : [] as $header) {
            try {
                $phpmailer->addCustomHeader((string) $header[0], (string) $header[1]);
            } catch (PHPMailerException) {
                continue;
            }
        }

        foreach (is_array($snapshot['attachments'] ?? null) ? $snapshot['attachments'] : [] as $item) {
            $bytes = is_array($item) ? base64_decode((string) ($item['data'] ?? ''), true) : false;
            if ($bytes === false) {
                throw new BuildException(FailureClass::Unknown, 'The stored copy of an attachment is damaged, so the message cannot be sent.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text is for the plugin log; renderers escape it at the output boundary.
            }

            $name        = (string) ($item['name'] ?? '');
            $encoding    = (string) ($item['encoding'] ?? PHPMailer::ENCODING_BASE64);
            $type        = (string) ($item['type'] ?? '');
            $disposition = (string) ($item['disposition'] ?? 'attachment');
            try {
                if ($disposition === 'inline') {
                    $phpmailer->addStringEmbeddedImage($bytes, (string) ($item['cid'] ?? ''), $name, $encoding, $type, 'inline');
                } else {
                    // Position 2 of an attachment is the name the recipient sees (the transports read it), so that is restored.
                    $shown = $name !== '' ? $name : (string) ($item['filename'] ?? '');
                    $phpmailer->addStringAttachment($bytes, $shown, $encoding, $type, $disposition);
                }
            } catch (PHPMailerException $e) {
                throw new BuildException(FailureClass::Unknown, 'An attachment in the stored copy could not be restored: ' . $e->getMessage()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text is for the plugin log; renderers escape it at the output boundary.
            }
        }

        return $phpmailer;
    }

    /**
     * @param array<array-key, array{0: string, 1: string}> $list
     * @return list<array{0: string, 1: string}>
     */
    private function pairs(array $list): array
    {
        return array_values(array_map(static fn (array $pair): array => [(string) $pair[0], (string) $pair[1]], $list));
    }

    /** @return array<array-key, int> */
    private function attachmentCounts(PHPMailer $mailer): array
    {
        $counts = [];
        foreach ($mailer->getAttachments() as $attachment) {
            if ($attachment[6] !== 'inline') {
                $name = (string) $attachment[2];
                $counts[$name] = ($counts[$name] ?? 0) + 1;
            }
        }

        return $counts;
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
