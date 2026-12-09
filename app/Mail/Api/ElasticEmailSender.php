<?php
/**
 * Sends and checks through the Elastic Email v4 API.
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Api;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Mail\TransportResult;
use MazeSmtp\Support\Http\HttpClient;
use MazeSmtp\Support\Http\HttpResponse;

/**
 * `POST /v4/emails/transactional` with the message as Elastic's JSON fields, and the account check (`GET /v4/account`).
 * The key travels in the `X-ElasticEmail-ApiKey` header and never in the URL. Every send carries an `Idempotency-Key`:
 * Elastic returns the stored answer, and does not send again, for the same key and the same body within 24 hours. So a
 * retry of the same message with the same key is safe, and a transport failure or a server error is retryable.
 *
 * @since 1.5.0
 */
final class ElasticEmailSender
{
    /** Seconds to wait for Elastic Email. A message with attachments can be large. */
    public const TIMEOUT = 60;

    /** Bytes of Elastic Email's reply kept in the delivery details. */
    public const REPLY_LIMIT = 2000;

    public const API = 'https://api.elasticemail.com/v4';

    public const SEND_PATH = '/emails/transactional';

    public const ACCOUNT_PATH = '/account';

    public const KEY_HEADER = 'X-ElasticEmail-ApiKey';

    public const IDEMPOTENCY_HEADER = 'Idempotency-Key';

    /** Seconds Elastic Email keeps an idempotency key: a repeat within that time gets the first result. */
    public const KEY_LIFETIME = 86400;

    /** The replacement for the key in a reply or a message. */
    public const MASK = '[redacted]';

    public function __construct(protected HttpClient $http)
    {
    }

    /**
     * Send one message. `$body` is Elastic's transactional body as JSON, exactly as the idempotency key was made for it;
     * `$details` are the lines the log keeps about the request (the path, the recipient count, the embedded images not sent).
     *
     * @since 1.5.0
     */
    public function send(string $apiKey, string $idempotencyKey, string $body, string $details): TransportResult
    {
        $response = $this->http->post(self::API . self::SEND_PATH, [
            'timeout' => self::TIMEOUT,
            'headers' => [
                self::KEY_HEADER         => $apiKey,
                self::IDEMPOTENCY_HEADER => $idempotencyKey,
                'Content-Type'           => 'application/json',
            ],
            'body'    => $body,
        ]);

        if ($response->failed()) {
            $error = $this->scrub((string) $response->error, $apiKey);

            // Retryable: the key makes a second try safe, so a timeout or a broken connection is not an unknown outcome.
            return TransportResult::failed(
                FailureClass::Connection,
                /* translators: %s: the transport error, with the key removed. */
                sprintf(__('Could not reach Elastic Email: %s', 'maze-smtp'), $error),
                '',
                $details . "\n" . $error,
            );
        }

        $details .= "\n" . sprintf('HTTP %d', $response->status);
        $reply    = $this->reply($response, $apiKey);
        $details  = trim($details . ($reply !== '' ? "\n" . $reply : ''));

        if ($response->successful()) {
            return $this->accepted($response, $details, $apiKey);
        }

        return $this->refused($response, $details, $apiKey);
    }

    /**
     * Ask Elastic Email whether the key can read the account. Sends no mail. A failure is not proof that the key is wrong:
     * the check needs the ViewAccount permission, and sending does not.
     *
     * @since 1.5.0
     * @return array{ok: bool, message: string, failure: ?FailureClass}
     */
    public function check(string $apiKey): array
    {
        $response = $this->http->get(self::API . self::ACCOUNT_PATH, [
            'timeout' => self::TIMEOUT,
            'headers' => [self::KEY_HEADER => $apiKey],
        ]);

        if ($response->failed()) {
            return [
                'ok'      => false,
                'message' => sprintf(
                    /* translators: %s: the transport error, with the key removed. */
                    __('Could not reach Elastic Email: %s', 'maze-smtp'),
                    $this->scrub((string) $response->error, $apiKey),
                ),
                'failure' => FailureClass::Connection,
            ];
        }

        if ($response->successful()) {
            return ['ok' => true, 'message' => __('Elastic Email accepts the API key for this account.', 'maze-smtp'), 'failure' => null];
        }

        if ($response->status >= 500) {
            /* translators: %d: the HTTP status Elastic Email returned. */
            return ['ok' => false, 'message' => sprintf(__('Elastic Email had a server error (HTTP %d). Run the check again.', 'maze-smtp'), $response->status), 'failure' => FailureClass::Server];
        }

        return [
            'ok'      => false,
            'message' => __('Elastic Email did not confirm the account. Check that the key is copied in full. If it is right, the key may lack the ViewAccount permission (VA), which this check needs. Sending does not need it: send a test email and check the inbox.', 'maze-smtp'),
            'failure' => FailureClass::Auth,
        ];
    }

    /**
     * The accepted message. Elastic Email's transaction ID is the provider message ID, and both IDs are in the details. A 2xx
     * reply is an acceptance, so a reply without IDs is still delivered; the details say that the IDs were missing. The IDs
     * are scrubbed like the reply, since a provider could echo the key back.
     *
     * @since 1.5.0
     */
    protected function accepted(HttpResponse $response, string $details, string $apiKey): TransportResult
    {
        $json          = $response->json();
        $transactionId = $this->idOf($json['TransactionID'] ?? null, $apiKey);
        $messageId     = $this->idOf($json['MessageID'] ?? null, $apiKey);

        $lines = [];
        if ($transactionId !== null) {
            $lines[] = 'TransactionID: ' . $transactionId;
        }
        if ($messageId !== null) {
            $lines[] = 'MessageID: ' . $messageId;
        }
        if ($lines === []) {
            $lines[] = __('Elastic Email returned no transaction or message ID.', 'maze-smtp');
        }
        $details = trim($details . "\n" . implode("\n", $lines));

        return TransportResult::delivered($details, $transactionId);
    }

    /**
     * One ID from the reply, scrubbed, or null when the reply has none.
     *
     * @since 1.5.0
     */
    protected function idOf(mixed $value, string $apiKey): ?string
    {
        return is_string($value) && $value !== '' ? $this->scrub($value, $apiKey) : null;
    }

    /**
     * The seconds the reply asks the sender to wait, when it says so in seconds. A date or any other value is ignored.
     *
     * @since 1.5.0
     */
    protected function retryAfter(HttpResponse $response): ?int
    {
        $value = trim($response->header('Retry-After'));

        return ctype_digit($value) ? (int) $value : null;
    }

    /**
     * Map a reply that is not a success to a failure class. Each class says whether a retry can succeed; the idempotency
     * key makes a retry of a request that was not executed, or that is still running, safe.
     *
     * @since 1.5.0
     */
    protected function refused(HttpResponse $response, string $details, string $apiKey): TransportResult
    {
        $said = $this->errorOf($response, $apiKey);

        // Elastic Email answers "APIKey Expired" for a key it does not accept; anchored, so a reason about content does not match.
        if ($response->status === 400 && preg_match('/^\s*api\s*key/i', $said) === 1) {
            return TransportResult::failed(FailureClass::Auth, __('Elastic Email did not accept the API key. Copy the key again from the Elastic Email dashboard, with no spaces.', 'maze-smtp'), '', $details);
        }

        if ($response->status === 400) {
            /* translators: %s: the reason Elastic Email gave. */
            return TransportResult::failed(FailureClass::ContentRejected, sprintf(__('Elastic Email refused the message: %s', 'maze-smtp'), $said !== '' ? $said : __('no reason was given.', 'maze-smtp')), '', $details);
        }

        if ($response->status === 401 || $response->status === 403) {
            return TransportResult::failed(FailureClass::Auth, __('Elastic Email did not accept the API key for this request. Check the key and that it has the SendHttp permission.', 'maze-smtp'), '', $details);
        }

        if ($response->status === 404) {
            return TransportResult::failed(FailureClass::Config, __('Elastic Email did not find the sending endpoint. Update MazeSMTP, then try again.', 'maze-smtp'), '', $details);
        }

        if ($response->status === 409) {
            return TransportResult::failed(FailureClass::Server, __('Elastic Email is still handling an earlier request for this message. MazeSMTP tries again later, and Elastic does not send the message twice.', 'maze-smtp'), (string) $response->status, $details, $this->retryAfter($response));
        }

        if ($response->status === 413) {
            return TransportResult::failed(FailureClass::ContentRejected, __('The message is too large for Elastic Email. Remove or shrink an attachment.', 'maze-smtp'), '', $details);
        }

        if ($response->status === 422) {
            return TransportResult::failed(FailureClass::ContentRejected, __('Elastic Email refused the request: this message\'s Idempotency-Key was used before with a different request. The first attempt may already have been sent, so check Elastic Email before you send the message again.', 'maze-smtp'), '', $details);
        }

        if ($response->status === 429) {
            return TransportResult::failed(FailureClass::RateLimited, __('Elastic Email is limiting sends for this account right now. MazeSMTP tries again later.', 'maze-smtp'), (string) $response->status, $details, $this->retryAfter($response));
        }

        if ($response->status === 503) {
            return TransportResult::failed(FailureClass::Server, __('Elastic Email was not ready and did not run the request. MazeSMTP tries again later.', 'maze-smtp'), (string) $response->status, $details, $this->retryAfter($response));
        }

        if ($response->status >= 500) {
            return TransportResult::failed(FailureClass::Server, __('Elastic Email had a server error. MazeSMTP tries again later.', 'maze-smtp'), (string) $response->status, $details);
        }

        /* translators: %d: the HTTP status Elastic Email returned. */
        return TransportResult::failed(FailureClass::Unknown, sprintf(__('Elastic Email answered with HTTP %d.', 'maze-smtp'), $response->status), '', $details);
    }

    /**
     * The reason in Elastic Email's error object, or the reply's text when there is none, with the key removed.
     *
     * @since 1.5.0
     */
    protected function errorOf(HttpResponse $response, string $apiKey): string
    {
        $json  = $response->json();
        $error = is_string($json['Error'] ?? null) ? $json['Error'] : '';

        return $this->scrub(trim($error !== '' ? $error : $response->body), $apiKey);
    }

    /**
     * Elastic Email's reply, for the delivery details: the status is already there, so only the body, limited and with the
     * key removed.
     *
     * @since 1.5.0
     */
    protected function reply(HttpResponse $response, string $apiKey): string
    {
        $body = trim($response->body);

        return $body === '' ? '' : substr($this->scrub($body, $apiKey), 0, self::REPLY_LIMIT);
    }

    /**
     * The text with the key taken out, so it can reach the log, the screen or a response.
     *
     * @since 1.5.0
     */
    protected function scrub(string $text, string $apiKey): string
    {
        return $apiKey === '' ? $text : str_replace($apiKey, self::MASK, $text);
    }
}
