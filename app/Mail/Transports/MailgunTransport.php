<?php
/**
 * Mailgun API transport.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Transports;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Mail\NetworkFailure;
use MazeSmtp\Mail\Redactor;
use MazeSmtp\Mail\TransportResult;
use MazeSmtp\Models\Connection;
use MazeSmtp\Support\Secrets;
use MazeSmtp\Support\Text;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Sends through Mailgun's HTTP API. PHPMailer builds the message exactly as it would for SMTP and the raw MIME is
 * posted to `messages.mime`, so the logged headers are the bytes Mailgun received and every `phpmailer_init`
 * customisation (DKIM, custom headers, embeds) survives.
 *
 * Settings: `domain` (the sending domain), `region` (`us` or `eu`) and `api_key` (encrypted with {@see Secrets}). The
 * `MAZE_SMTP_MAILGUN_API_KEY` constant, when `wp-config.php` defines it, is the key of every Mailgun connection and
 * nothing is stored.
 * Every attempt keeps the request line, the HTTP status and Mailgun's reply as its delivery details; the key and the
 * message content are never logged.
 *
 * @since 0.1.0
 */
class MailgunTransport implements Transport
{
    /** Seconds to wait for Mailgun. */
    public const TIMEOUT = 15;

    /** API base by region. */
    public const ENDPOINTS = [
        'us' => 'https://api.mailgun.net',
        'eu' => 'https://api.eu.mailgun.net',
    ];

    /** Bytes of Mailgun's reply kept in the delivery details. */
    public const REPLY_LIMIT = 2000;

    public function __construct(protected Secrets $secrets)
    {
    }

    public function mailer(): string
    {
        return 'mailgun';
    }

    public function problem(Connection $connection): ?string
    {
        if ((string) $connection->setting('domain', '') === '') {
            return __('The Mailgun sending domain is missing.', 'maze-smtp');
        }

        if ($this->apiKey($connection) === null) {
            return __('The Mailgun API key is missing or can no longer be read (the site\'s security keys changed). Enter it again.', 'maze-smtp');
        }

        return null;
    }

    public function normalize(array $input, array $current): array
    {
        $errors = [];
        $domain = strtolower(trim(sanitize_text_field((string) ($input['domain'] ?? ''))));
        $domain = (string) preg_replace('#^[a-z]+://#', '', $domain);
        $region = (string) ($input['region'] ?? 'us');
        $key    = trim((string) ($input['api_key'] ?? ''));

        // A host name only: it becomes part of the request path.
        if (!preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $domain)) {
            $errors['settings.domain'][] = __('Enter the sending domain as it appears in Mailgun, for example mg.example.com.', 'maze-smtp');
        }

        if (!isset(self::ENDPOINTS[$region])) {
            $errors['settings.region'][] = __('Choose the US or EU region.', 'maze-smtp');
        }

        // An empty key keeps the stored one, so the form never needs to show it.
        $stored = null;
        if ($this->secrets->constant('MAILGUN_API_KEY') !== null) {
            $stored = null;
        } elseif ($key !== '') {
            if (preg_match('/\s/', $key) || strlen($key) < 16) {
                $errors['settings.api_key'][] = __('That does not look like a Mailgun API key. Copy it again from Mailgun.', 'maze-smtp');
            } elseif (!$this->secrets->canEncrypt()) {
                $errors['settings.api_key'][] = __('Set a random MAZE_SMTP_SECRET_KEY (at least 32 characters) or unique WordPress keys and salts in wp-config.php before saving credentials.', 'maze-smtp');
            } else {
                $stored = $this->secrets->encrypt($key);
            }
        } elseif (is_string($current['api_key'] ?? null) && $current['api_key'] !== '') {
            $stored = $current['api_key'];
        } else {
            $errors['settings.api_key'][] = __('Enter the API key.', 'maze-smtp');
        }

        return [
            'settings' => [
                'domain'  => $domain,
                'region'  => $region,
                'api_key' => $stored,
            ],
            'errors'   => $errors,
        ];
    }

    public function publicSettings(Connection $connection): array
    {
        return [
            'domain'      => (string) $connection->setting('domain', ''),
            'region'      => (string) $connection->setting('region', 'us'),
            'has_api_key' => is_string($connection->setting('api_key')) && $connection->setting('api_key') !== '',
            'api_key_constant' => $this->secrets->constant('MAILGUN_API_KEY') !== null,
        ];
    }

    public function configure(PHPMailer $mailer, Connection $connection): void
    {
        // Build the message as for SMTP: CRLF line endings, To and Subject in the header block, no Bcc header.
        // PHPMailer never sends it; this transport posts the result.
        $mailer->isSMTP();
    }

    public function send(PHPMailer $mailer, Connection $connection): TransportResult
    {
        $this->configure($mailer, $connection);
        $endpoint = $this->endpoint($connection);
        $request  = 'POST ' . $endpoint;

        try {
            PreSend::run($mailer);
            $mime = $mailer->getSentMIMEMessage();
        } catch (PHPMailerException $e) {
            return TransportResult::failed(FailureClass::ContentRejected, trim($e->getMessage()), '', $request);
        } finally {
            // The global mailer outlives this attempt; the next build starts from PHP mail as core does.
            $mailer->isMail();
        }

        // Mailgun delivers to the envelope recipients given here, not to the headers: To, Cc and Bcc alike.
        $recipients = array_keys($mailer->getAllRecipientAddresses());
        $boundary   = 'maze-smtp-' . bin2hex(random_bytes(12));

        $response = wp_remote_post($endpoint, [
            'timeout'     => self::TIMEOUT,
            'redirection' => 0,
            'headers'     => [
                'Authorization' => 'Basic ' . base64_encode('api:' . (string) $this->apiKey($connection)),
                'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
            ],
            'body'        => $this->multipart($boundary, $recipients, $mime),
        ]);

        $details = $request . "\n" . sprintf('Recipients: %d', count($recipients));

        if (is_wp_error($response)) {
            // A transport error may echo the request, so the key is removed before the text is stored or shown.
            $key   = (string) $this->apiKey($connection);
            $error = $key === '' ? $response->get_error_message() : str_replace($key, Redactor::MASK, $response->get_error_message());

            return TransportResult::failed(NetworkFailure::outcome($error), NetworkFailure::explain('Mailgun', $error), '', $details . "\n" . $error);
        }

        return $this->interpret(
            (int) wp_remote_retrieve_response_code($response),
            (string) wp_remote_retrieve_body($response),
            $details,
            (string) $this->apiKey($connection)
        );
    }

    /**
     * Turn Mailgun's reply into a result: `200` with a message id is delivered, anything else a classified failure.
     *
     * @since 0.1.0
     *
     * @param string $secret The API key, which a reply must never show: it is masked before anything is kept.
     */
    public function interpret(int $status, string $body, string $details = '', string $secret = ''): TransportResult
    {
        // A proxy or the provider may echo the key back: it is masked before the reply is kept or classified.
        if ($secret !== '') {
            $body = str_replace($secret, Redactor::MASK, $body);
        }
        $reply   = trim(Text::cutBytes($body, self::REPLY_LIMIT));
        $details = trim($details . "\n" . sprintf('HTTP %d', $status) . ($reply !== '' ? "\n" . $reply : ''));
        $json    = json_decode($body, true);
        $said    = is_array($json) && is_string($json['message'] ?? null) ? trim($json['message']) : trim(wp_strip_all_tags($reply));

        if ($status >= 200 && $status < 300) {
            $id = is_array($json) && is_string($json['id'] ?? null) ? trim($json['id'], " <>") : null;

            return TransportResult::delivered($details, $id !== '' ? $id : null);
        }

        [$failure, $hint] = match (true) {
            $status === 401 => [FailureClass::Auth, __('Check the API key: use a sending key or the private API key, from the same region as the domain.', 'maze-smtp')],
            $status === 403 => [FailureClass::Config, __('Mailgun does not allow this domain to send to this address. Sandbox domains send only to authorised recipients.', 'maze-smtp')],
            $status === 404 => [FailureClass::Config, __('Check the sending domain and the region (US or EU): Mailgun does not know this domain there.', 'maze-smtp')],
            $status === 413 => [FailureClass::ContentRejected, __('The message is larger than Mailgun accepts (25 MB with attachments).', 'maze-smtp')],
            $status === 429 => [FailureClass::RateLimited, ''],
            $status === 400 && (bool) preg_match("/'?(?:to|recipient)s?'? (?:parameter|address)/i", $said) => [FailureClass::RecipientRejected, ''],
            $status === 400 => [FailureClass::ContentRejected, ''],
            $status >= 500  => [FailureClass::Server, ''],
            default         => [FailureClass::Unknown, ''],
        };

        $error = $said !== ''
            /* translators: 1: HTTP status code, 2: Mailgun's reply. */
            ? sprintf(__('Mailgun refused the message (HTTP %1$d): %2$s', 'maze-smtp'), $status, $said)
            /* translators: %d: HTTP status code. */
            : sprintf(__('Mailgun refused the message (HTTP %d).', 'maze-smtp'), $status);

        return TransportResult::failed($failure, $hint !== '' ? $error . ' ' . $hint : $error, (string) $status, $details);
    }

    /**
     * The `messages.mime` URL of the connection's domain and region.
     *
     * @since 0.1.0
     */
    public function endpoint(Connection $connection): string
    {
        $region = (string) $connection->setting('region', 'us');

        return (self::ENDPOINTS[$region] ?? self::ENDPOINTS['us']) . '/v3/' . rawurlencode((string) $connection->setting('domain', '')) . '/messages.mime';
    }

    /**
     * The form body: one `to` field per envelope recipient and the MIME message as a file.
     *
     * @param list<string> $recipients
     */
    protected function multipart(string $boundary, array $recipients, string $mime): string
    {
        $body = '';
        foreach ($recipients as $address) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"to\"\r\n\r\n{$address}\r\n";
        }

        return $body
            . "--{$boundary}\r\nContent-Disposition: form-data; name=\"message\"; filename=\"message.eml\"\r\nContent-Type: message/rfc822\r\n\r\n"
            . $mime . "\r\n--{$boundary}--\r\n";
    }

    protected function apiKey(Connection $connection): ?string
    {
        $constant = $this->secrets->constant('MAILGUN_API_KEY');
        if ($constant !== null) {
            return $constant;
        }

        $plain = $this->secrets->decrypt(is_string($connection->setting('api_key')) ? $connection->setting('api_key') : null);

        return $plain === null || $plain === '' ? null : $plain;
    }
}
