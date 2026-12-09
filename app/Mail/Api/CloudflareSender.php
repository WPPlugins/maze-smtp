<?php
/**
 * Sends and checks through the Cloudflare Email Sending API.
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
use MazeSmtp\Support\Text;

/**
 * `send_raw` with the MIME message the caller built, and the token check. Both use the connection's API token as a
 * bearer token. The token never reaches the delivery details, the log or a response.
 *
 * A failure is either before the request reached Cloudflare (no mail was sent, so a retry is safe) or after it may
 * have (a timeout or a broken connection, so the send is not retried: see {@see FailureClass::OutcomeUnknown}). A server
 * error that Cloudflare sends in reply is also not retried, because the reply does not say whether the message was
 * accepted. A server error with no Cloudflare reply, such as a gateway's, is retried.
 *
 * @since 1.5.0
 */
final class CloudflareSender
{
    /** Seconds to wait for Cloudflare. */
    public const TIMEOUT = 30;

    /** Bytes of Cloudflare's reply kept in the delivery details. */
    public const REPLY_LIMIT = 2000;

    public const API = 'https://api.cloudflare.com/client/v4';

    public const SEND_PATH = '/email/sending/send_raw';

    public const VERIFY_PATH = '/tokens/verify';

    /** Cloudflare sends to at most 50 recipients per message: To, Cc and Bcc together. */
    public const MAX_RECIPIENTS = 50;

    /** The message size limit: 25 MiB, attachments included, as Cloudflare states it for Email Sending. */
    public const MAX_MIME_BYTES = 26_214_400;

    /**
     * cURL errors raised before the request reached the server (could not resolve the host, could not connect, TLS
     * handshake or certificate failure). The provider cannot have accepted the message after one of these.
     */
    public const PRE_SEND_CURL_CODES = [6, 7, 35, 60];

    /** The same errors named in words, for a message that carries no cURL code. */
    private const PRE_SEND_PHRASES = '/could not resolve host|couldn\'t connect|could not connect|failed to connect|ssl connect|certificate/i';

    /** The replacement for the token in a reply, a message or a detail. */
    public const MASK = '[redacted]';

    public function __construct(protected HttpClient $http)
    {
    }

    /**
     * Send one raw MIME message. Cloudflare delivers to the envelope recipients given here: To, Cc and Bcc alike.
     *
     * @since 1.5.0
     * @param list<string> $recipients The envelope recipients.
     */
    public function send(string $accountId, string $token, string $from, array $recipients, string $mime): TransportResult
    {
        $recipients = array_values(array_filter($recipients, static fn (string $address): bool => $address !== ''));

        if ($recipients === []) {
            return TransportResult::failed(FailureClass::RecipientRejected, __('No valid recipient was given.', 'maze-smtp'));
        }

        if (count($recipients) > self::MAX_RECIPIENTS) {
            /* translators: %d: the most recipients one message may have. */
            return TransportResult::failed(FailureClass::RecipientRejected, sprintf(__('Cloudflare sends to at most %d recipients per message, counting To, Cc and Bcc together. Send to fewer recipients.', 'maze-smtp'), self::MAX_RECIPIENTS));
        }

        if (strlen($mime) > self::MAX_MIME_BYTES) {
            return TransportResult::failed(FailureClass::ContentRejected, __('The message is larger than Cloudflare accepts: 25 MiB per message, attachments included. Remove or shrink an attachment.', 'maze-smtp'));
        }

        $body = json_encode(['from' => $from, 'recipients' => $recipients, 'mime_message' => $mime]);
        if ($body === false) {
            return TransportResult::failed(FailureClass::ContentRejected, __('The message could not be encoded for Cloudflare, so nothing was sent. Check the message for invalid characters.', 'maze-smtp'));
        }

        $path    = $this->accountPath($accountId) . self::SEND_PATH;
        // The label is stored with the attempt, in the site's language at send time.
        /* translators: %d is the number of recipients of the message. */
        $details = sprintf("POST %s\n%s", $path, sprintf(__('Recipients: %d', 'maze-smtp'), count($recipients)));

        $response = $this->http->post(self::API . $path, [
            'timeout' => self::TIMEOUT,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json',
            ],
            'body'    => $body,
        ]);

        if ($response->failed()) {
            $error = $this->scrub((string) $response->error, $token);

            if ($this->failedBeforeSend($error)) {
                return TransportResult::failed(
                    FailureClass::Connection,
                    /* translators: %s: the transport error, with the token removed. */
                    sprintf(__('Could not reach Cloudflare: %s', 'maze-smtp'), $error),
                    '',
                    $details . "\n" . $error,
                );
            }

            return TransportResult::failed(
                FailureClass::OutcomeUnknown,
                /* translators: %s: the transport error. */
                sprintf(__('Cloudflare did not give an answer, so the message may already have been sent. Check the Cloudflare sending log before sending it again: %s', 'maze-smtp'), $error),
                '',
                $details . "\n" . $error,
            );
        }

        $details .= "\n" . sprintf('HTTP %d', $response->status);
        $reply    = $this->reply($response, $token);
        $details  = trim($details . ($reply !== '' ? "\n" . $reply : ''));

        if ($response->successful() && ($response->json()['success'] ?? false) === true) {
            return $this->accepted($response->json(), $recipients, $details, $token);
        }

        return $this->refused($response, $details, $token);
    }

    /**
     * Ask Cloudflare whether the token is valid for the account. Sends no mail. It does not test the Email Sending Write
     * permission or the sending domain: only a test email does.
     *
     * @since 1.5.0
     * @return array{ok: bool, message: string, failure: ?FailureClass}
     */
    public function check(string $accountId, string $token): array
    {
        $response = $this->http->get(self::API . $this->accountPath($accountId) . self::VERIFY_PATH, [
            'timeout' => self::TIMEOUT,
            'headers' => ['Authorization' => 'Bearer ' . $token],
        ]);

        if ($response->failed()) {
            /* translators: %s: the transport error, with the token removed. */
            return ['ok' => false, 'message' => sprintf(__('Could not reach Cloudflare: %s', 'maze-smtp'), $this->scrub((string) $response->error, $token)), 'failure' => FailureClass::Connection];
        }

        if ($response->successful() && ($response->json()['success'] ?? false) === true) {
            $status = $this->tokenStatus($response);

            // A 2xx reply is taken as good unless it says otherwise. A token that is not active is such a sign.
            if ($status !== null && $status !== 'active') {
                return ['ok' => false, 'message' => $this->inactiveTokenMessage($status), 'failure' => FailureClass::Auth];
            }

            return [
                'ok'      => true,
                'message' => __('Cloudflare accepts the API token for this account ID. The check sends no mail. It does not test the Email Sending Write permission or the sending domain; a test email does.', 'maze-smtp'),
                'failure' => null,
            ];
        }

        if ($response->status === 404) {
            return [
                'ok'      => false,
                'message' => __('Cloudflare did not find this account ID or this check (HTTP 404). Check the account ID. If it is right, send a test email to confirm the connection.', 'maze-smtp'),
                'failure' => FailureClass::Config,
            ];
        }

        if ($response->status >= 500) {
            /* translators: %d: HTTP status code. */
            return ['ok' => false, 'message' => sprintf(__('Cloudflare had a server error (HTTP %d). The token was not judged. Run the check again.', 'maze-smtp'), $response->status), 'failure' => FailureClass::Server];
        }

        [$code, $said]    = $this->errorOf($response, $token);
        [$failure, $hint] = $this->classify($response->status, $code);

        /* translators: %d: HTTP status code. */
        $message = trim(sprintf(__('Cloudflare refused the API token (HTTP %d).', 'maze-smtp'), $response->status) . ($said !== '' ? ' ' . $said : '') . ($hint !== '' ? ' ' . $hint : ''));

        return ['ok' => false, 'message' => $message, 'failure' => $failure];
    }

    /**
     * The failure class and the hint for a Cloudflare refusal. The Cloudflare error code decides first, then the HTTP
     * status.
     *
     * @since 1.5.0
     * @return array{0: FailureClass, 1: string} The class and the hint ('' when there is none).
     */
    public function classify(int $status, int $code): array
    {
        // The codes follow Cloudflare's Email Sending error table (REST API page, error codes 10000 to 10208).
        return match (true) {
            $code === 10208 => [FailureClass::Config, __('The account\'s plan allows mail only to verified destination addresses. On the Workers Free plan, that is the rule.', 'maze-smtp')],
            $code === 10205 => [FailureClass::RecipientRejected, __('Cloudflare suppressed a recipient or the sender, so the message was not sent. Check the recipient addresses and the sender address.', 'maze-smtp')],
            $code === 10206 => [FailureClass::Server, __('Cloudflare was not ready to send, and no email was sent. Retry later.', 'maze-smtp')],
            $code === 10004, $status === 429 => [FailureClass::RateLimited, ''],
            $code === 10105 => [FailureClass::Config, __('This Cloudflare account is not entitled to Email Sending. Check the account plan in the Cloudflare dashboard.', 'maze-smtp')],
            $code === 10204 => [FailureClass::Config, __('The sender domain is not set up for Email Sending on this account. Onboard it under Compute → Email Service → Email Sending, and use it in the From address.', 'maze-smtp')],
            $code === 10203 || $code === 10207 => [FailureClass::Config, __('Cloudflare has paused Email Sending for this account or zone. Check the account in the Cloudflare dashboard.', 'maze-smtp')],
            $code === 10101 || $code === 10102 || $code === 10103 || $status === 401 || $status === 403 => [FailureClass::Auth, __('Check the API token: it must belong to this account and have the Email Sending Write permission.', 'maze-smtp')],
            $code === 10200 => [FailureClass::ContentRejected, __('The message is larger than Cloudflare accepts. Remove or shrink an attachment.', 'maze-smtp')],
            $status === 404 => [FailureClass::Config, __('Cloudflare did not find the account or the resource it was asked for (resource not found). Check the account ID.', 'maze-smtp')],
            $status === 400 => [FailureClass::ContentRejected, ''],
            $status >= 500  => [FailureClass::Server, ''],
            default         => [FailureClass::Unknown, ''],
        };
    }

    /**
     * Whether an error text describes a request that never left: the cURL code when there is one, else the words of the
     * same errors. A timeout or any other error is not one of these, so the send is not retried.
     *
     * @since 1.5.0
     */
    public function failedBeforeSend(string $error): bool
    {
        if (preg_match('/cURL error (\d+)/i', $error, $match) === 1) {
            return in_array((int) $match[1], self::PRE_SEND_CURL_CODES, true);
        }

        return preg_match(self::PRE_SEND_PHRASES, $error) === 1;
    }

    /**
     * A 2xx reply with `success: true` is an accepted message. The refusals Cloudflare lists per recipient decide the
     * result: every recipient refused is a failure; some refused is a success, with the refused addresses in the details.
     *
     * @param array<string, mixed> $json
     * @param list<string> $recipients
     */
    protected function accepted(array $json, array $recipients, string $details, string $token): TransportResult
    {
        $result = is_array($json['result'] ?? null) ? $json['result'] : [];
        $id     = is_string($result['message_id'] ?? null) ? trim($result['message_id']) : '';
        // An id that shows the token in any form is not kept: the log and the API would show it.
        if ($id === '' || $this->scrub($id, $token) !== $id || preg_match('/^[\x21-\x7e]{1,255}$/', $id) !== 1) {
            $id = '';
        }

        $refused = array_values(array_unique(array_merge(
            $this->addresses($result['permanent_bounces'] ?? null),
            $this->addresses($result['suppressed_recipients'] ?? null),
        )));

        if ($refused !== []) {
            $refusedKeys = array_map('strtolower', $refused);
            $sent        = array_filter($recipients, static fn (string $address): bool => !in_array(strtolower($address), $refusedKeys, true));

            if ($sent === []) {
                return TransportResult::failed(
                    FailureClass::RecipientRejected,
                    __('Cloudflare sent to none of the recipients: each was refused as a permanent bounce or a suppressed address.', 'maze-smtp'),
                    '',
                    $details . "\n" . $this->scrub(sprintf(/* translators: %s is a list of email addresses. */ __('Refused: %s', 'maze-smtp'), implode(', ', $refused)), $token),
                );
            }

            $details .= "\n" . $this->scrub(sprintf(/* translators: %s is a list of email addresses. */ __('Not sent (refused by Cloudflare): %s', 'maze-smtp'), implode(', ', $refused)), $token);
        }

        return TransportResult::delivered($details, $id !== '' ? $id : null);
    }

    /**
     * The result of a refusal: the class, Cloudflare's reply, the hint and the status.
     */
    protected function refused(HttpResponse $response, string $details, string $token): TransportResult
    {
        [$code, $said]    = $this->errorOf($response, $token);
        [$failure, $hint] = $this->classify($response->status, $code);

        // A retry is safe only when Cloudflare refused the request before accepting it. A retryable class from a reply that may
        // come after acceptance is not retried: a reply below 400 that is not the success reply, or a server error in
        // Cloudflare's own envelope (owner decisions, register Turn 18 and the review round 2 reading). 10206 is the
        // exception, since Cloudflare says in that reply that no email was sent. A server error with no Cloudflare reply,
        // such as a gateway's, stays retryable.
        if ($failure->isRetryable() && $this->mayHaveBeenAccepted($response, $code)) {
            $failure = FailureClass::OutcomeUnknown;
            $hint    = $response->status < 400
                ? __('Cloudflare replied without confirming that it accepted the message, so the message may already have been sent. MazeSMTP does not retry it. Check the Cloudflare sending log before sending it again.', 'maze-smtp')
                : __('Cloudflare answered with a server error after it received the request, so the message may already have been sent. MazeSMTP does not retry it. Check the Cloudflare sending log before sending it again.', 'maze-smtp');
        }

        if ($failure === FailureClass::OutcomeUnknown) {
            $error = $this->unknownOutcomeError($response, $said);
        } else {
            $error = $said !== ''
                /* translators: 1: HTTP status code, 2: Cloudflare's reply. */
                ? sprintf(__('Cloudflare refused the message (HTTP %1$d): %2$s', 'maze-smtp'), $response->status, $said)
                /* translators: %d: HTTP status code. */
                : sprintf(__('Cloudflare refused the message (HTTP %d).', 'maze-smtp'), $response->status);
        }

        // The Cloudflare error code names the refusal when there is one; the HTTP status is in the error text.
        $reported = $code !== 0 ? (string) $code : (string) $response->status;

        return TransportResult::failed($failure, $hint !== '' ? $error . ' ' . $hint : $error, $reported, $details);
    }

    /**
     * Whether the reply is Cloudflare's own JSON envelope, which carries a boolean `success`. A reply from a gateway or a
     * host has no such field, so it is not the provider's answer.
     */
    protected function answered(HttpResponse $response): bool
    {
        return is_bool($response->json()['success'] ?? null);
    }

    /**
     * Whether a refused reply may come after Cloudflare accepted the message: any reply below 400 that is not the success
     * reply, or a server error in Cloudflare's own envelope other than 10206.
     */
    protected function mayHaveBeenAccepted(HttpResponse $response, int $code): bool
    {
        if ($response->status < 400) {
            return true;
        }

        return $response->status >= 500 && $code !== 10206 && $this->answered($response);
    }

    /**
     * The error text for a reply whose outcome is unknown: a reply below 400 without the success reply, or a server error.
     */
    protected function unknownOutcomeError(HttpResponse $response, string $said): string
    {
        if ($response->status < 400) {
            return $said !== ''
                /* translators: 1: HTTP status code, 2: Cloudflare's reply. */
                ? sprintf(__('Cloudflare replied HTTP %1$d without confirming that it accepted the message: %2$s', 'maze-smtp'), $response->status, $said)
                /* translators: %d: HTTP status code. */
                : sprintf(__('Cloudflare replied HTTP %d without confirming that it accepted the message.', 'maze-smtp'), $response->status);
        }

        return $said !== ''
            /* translators: 1: HTTP status code, 2: Cloudflare's reply. */
            ? sprintf(__('Cloudflare returned a server error (HTTP %1$d): %2$s', 'maze-smtp'), $response->status, $said)
            /* translators: %d: HTTP status code. */
            : sprintf(__('Cloudflare returned a server error (HTTP %d).', 'maze-smtp'), $response->status);
    }

    /**
     * The token status Cloudflare reports, lower-cased (`active`, `disabled` or `expired`). `null` when the reply has no
     * status field, which is no sign of an anomaly. A status field that is present but is not text (empty, null, a number)
     * comes back as an empty string, so it is not active.
     */
    protected function tokenStatus(HttpResponse $response): ?string
    {
        $result = $response->json()['result'] ?? null;
        if (!is_array($result) || !array_key_exists('status', $result)) {
            return null;
        }

        return is_string($result['status']) ? strtolower(trim($result['status'])) : '';
    }

    /**
     * The check's message for a token that is not active. The status text from Cloudflare is not echoed.
     */
    protected function inactiveTokenMessage(string $status): string
    {
        return match ($status) {
            'disabled' => __('Cloudflare reports the API token as disabled. Enable it, or create a new token with the Email Sending Write permission, in the Cloudflare dashboard.', 'maze-smtp'),
            'expired'  => __('Cloudflare reports the API token as expired. Create a new token with the Email Sending Write permission in the Cloudflare dashboard.', 'maze-smtp'),
            default    => __('Cloudflare reports the API token as not active. Check it in the Cloudflare dashboard.', 'maze-smtp'),
        };
    }

    /**
     * The first error of a Cloudflare reply: its code (0 when there is none) and its message, with the token removed.
     *
     * @return array{0: int, 1: string}
     */
    protected function errorOf(HttpResponse $response, string $token): array
    {
        $errors = $response->json()['errors'] ?? [];
        $first  = is_array($errors) && isset($errors[0]) && is_array($errors[0]) ? $errors[0] : [];

        $code = is_numeric($first['code'] ?? null) ? (int) $first['code'] : 0;
        $text = is_string($first['message'] ?? null) ? $first['message'] : '';

        return [$code, trim(Text::cutBytes($this->scrub($text, $token), 300))];
    }

    /**
     * The reply, with the token removed, then trimmed to the limit.
     */
    protected function reply(HttpResponse $response, string $token): string
    {
        return trim(Text::cutBytes($this->scrub($response->body, $token), self::REPLY_LIMIT));
    }

    /**
     * The text with the token masked as given, URL-encoded, and in any bearer header.
     */
    protected function scrub(string $text, string $token): string
    {
        $masked = str_replace($this->tokenForms($token), self::MASK, $text);

        return preg_replace('/Bearer\s+[^\s"\',]+/i', 'Bearer ' . self::MASK, $masked) ?? $masked;
    }

    /**
     * The forms the token takes in a reply or a message: as given, URL-encoded, and escaped inside a JSON string (with and
     * without the escaped slash). A token of letters, digits, `-` and `_` has one form.
     *
     * @return list<string>
     */
    protected function tokenForms(string $token): array
    {
        if ($token === '') {
            return [];
        }

        $forms = [$token, rawurlencode($token), urlencode($token)];
        foreach ([0, JSON_UNESCAPED_SLASHES] as $flags) {
            $json = json_encode($token, $flags);
            if (is_string($json) && strlen($json) > 2) {
                $forms[] = substr($json, 1, -1);
            }
        }

        return array_values(array_unique($forms));
    }

    /**
     * The email addresses in a Cloudflare list, skipping anything that is not a non-empty string.
     *
     * @return list<string>
     */
    protected function addresses(mixed $list): array
    {
        if (!is_array($list)) {
            return [];
        }

        $addresses = [];
        foreach ($list as $item) {
            if (is_string($item) && $item !== '') {
                $addresses[] = $item;
            }
        }

        return $addresses;
    }

    /**
     * The account path of the API, with the account ID escaped.
     */
    protected function accountPath(string $accountId): string
    {
        return '/accounts/' . rawurlencode($accountId);
    }
}
