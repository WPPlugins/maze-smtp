<?php
/**
 * Sends and checks through the Amazon SES API (SESv2).
 *
 * @package MazeSmtp
 * @since   1.4.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Api;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Mail\TransportResult;
use MazeSmtp\Support\Http\HttpClient;
use MazeSmtp\Support\Http\HttpResponse;

/**
 * `SendEmail` with the raw MIME message, and `GetAccount` for the connection check. Both are signed with {@see AwsSigV4}
 * using the connection's IAM access key. The access key ID, the secret and the `Authorization` header never reach the
 * delivery details, the log or a response.
 *
 * Settings the caller passes: the API region, the credentials, the envelope sender and recipients, the MIME message and
 * an optional configuration set name (sent as `ConfigurationSetName`, the documented SESv2 field).
 *
 * @since 1.4.0
 */
final class SesSender
{
    /** Seconds to wait for Amazon SES. */
    public const TIMEOUT = 30;

    /** Bytes of Amazon SES's reply kept in the delivery details. */
    public const REPLY_LIMIT = 2000;

    public const SEND_PATH = '/v2/email/outbound-emails';

    public const ACCOUNT_PATH = '/v2/email/account';

    /** Amazon SES accepts at most 50 recipients per message: To, Cc and Bcc together (AWS quotas, "Sender and recipient quotas"). */
    public const MAX_RECIPIENTS = 50;

    /**
     * The message size limit, after base64 encoding, as AWS states it ("Message quotas": 40 MB, attachments included). The
     * smaller reading of MB is used, so a message that passes here passes AWS's limit whichever reading AWS means.
     */
    public const MAX_MESSAGE_BYTES = 40_000_000;

    public const SERVICE = 'ses';

    /**
     * Error types that mean the keys, the signature or the permission were refused, whatever HTTP status the reply carries.
     * The bare names and the aliases follow the legacy classifier, which AWS's JSON protocol returns for some operations.
     */
    private const AUTH_TYPES = [
        'AccessDenied',
        'AccessDeniedException',
        'AuthFailure',
        'UnauthorizedOperation',
        'UnrecognizedClientException',
        'InvalidClientTokenId',
        'MissingAuthenticationToken',
        'ExpiredToken',
        'ExpiredTokenException',
        'IncompleteSignature',
        'SignatureDoesNotMatch',
        'InvalidSignatureException',
    ];

    /** Error types for a throttled request: retry later. */
    private const THROTTLE_TYPES = ['Throttling', 'ThrottlingException', 'TooManyRequestsException'];

    /** Error types for a request whose fields Amazon SES will not accept. Retrying the same request will not help. */
    private const VALIDATION_TYPES = ['ValidationException', 'ValidationError'];

    /** The replacement for every credential in a reply, a message or a hint. */
    public const MASK = '[redacted]';

    /**
     * The shape of an Amazon SES message ID: hexadecimal digits and hyphens. A value of another shape is not stored, so a
     * credential that a reply carries in its MessageId (an access key ID has upper-case letters that are not hexadecimal)
     * never reaches the delivery history.
     */
    public const MESSAGE_ID_PATTERN = '/^[0-9a-f][0-9a-f-]{7,127}$/i';

    public function __construct(protected HttpClient $http)
    {
    }

    /**
     * Send one raw MIME message. Amazon SES delivers to the recipients given here, To, Cc and Bcc alike.
     *
     * @since 1.4.0
     * @param array{access_key_id: string, secret_access_key: string} $credentials
     * @param array{to: list<string>, cc: list<string>, bcc: list<string>} $destination
     */
    public function send(
        string $region,
        array $credentials,
        string $from,
        array $destination,
        string $mime,
        ?string $configurationSet,
        ?\DateTimeImmutable $now = null,
        ?string $feedbackAddress = null,
    ): TransportResult {
        $host = SesRegions::apiHost($region);
        if ($host === null) {
            /* translators: %s: the region code. */
            return TransportResult::failed(FailureClass::Config, sprintf(__('Amazon SES has no endpoint in the region "%s". Choose another region.', 'maze-smtp'), $region));
        }

        $lists = array_filter(
            ['ToAddresses' => $destination['to'], 'CcAddresses' => $destination['cc'], 'BccAddresses' => $destination['bcc']],
            static fn (array $list): bool => $list !== [],
        );
        $recipients = array_sum(array_map('count', $lists));
        if ($recipients === 0) {
            return TransportResult::failed(FailureClass::RecipientRejected, __('No valid recipient was given.', 'maze-smtp'));
        }
        if ($recipients > self::MAX_RECIPIENTS) {
            /* translators: %d: the most recipients one message may have. */
            return TransportResult::failed(FailureClass::RecipientRejected, sprintf(__('Amazon SES sends to at most %d recipients per message, counting To, Cc and Bcc together. Send to fewer recipients.', 'maze-smtp'), self::MAX_RECIPIENTS));
        }

        $encoded = base64_encode($mime);
        if (strlen($encoded) > self::MAX_MESSAGE_BYTES) {
            return TransportResult::failed(FailureClass::ContentRejected, __('The message is larger than Amazon SES accepts: 40 MB per message, attachments included, after base64 encoding. Remove or shrink an attachment.', 'maze-smtp'));
        }

        $payload = [
            'FromEmailAddress' => $from,
            'Destination'      => $lists,
            'Content'          => ['Raw' => ['Data' => $encoded]],
        ];
        if ($configurationSet !== null && $configurationSet !== '') {
            $payload['ConfigurationSetName'] = $configurationSet;
        }
        if ($feedbackAddress !== null && $feedbackAddress !== '') {
            // Amazon SES sends bounce and complaint notifications to this address (SESv2 FeedbackForwardingEmailAddress).
            $payload['FeedbackForwardingEmailAddress'] = $feedbackAddress;
        }

        $url     = 'https://' . $host . self::SEND_PATH;
        $body    = (string) json_encode($payload);
        $details = sprintf("POST %s\nRecipients: %d", self::SEND_PATH, $recipients);

        $response = $this->http->post($url, [
            'timeout' => self::TIMEOUT,
            'headers' => $this->signed('POST', $url, ['Content-Type' => 'application/json'], $body, $region, $credentials, $now),
            'body'    => $body,
        ]);

        if ($response->failed()) {
            $error = $this->scrub((string) $response->error, $credentials);

            return TransportResult::failed(
                FailureClass::Connection,
                /* translators: %s: the transport error. */
                sprintf(__('Could not reach Amazon SES: %s', 'maze-smtp'), $error),
                '',
                $details . "\n" . $error,
            );
        }

        $details .= "\n" . sprintf('HTTP %d', $response->status);

        if ($response->successful()) {
            $id      = $response->json()['MessageId'] ?? null;
            $reply   = $this->reply($response, $credentials);
            $details = trim($details . ($reply !== '' ? "\n" . $reply : ''));

            // Amazon SES answers an accepted message with its MessageId. A 200 without one (a proxy page, say) does not
            // confirm that the message was accepted, so it is not reported as delivered.
            if (!is_string($id) || $id === '') {
                return TransportResult::failed(
                    FailureClass::Unknown,
                    __('Amazon SES answered without a message ID, so the send cannot be confirmed. Check the SES sending statistics before sending the message again.', 'maze-smtp'),
                    (string) $response->status,
                    $details,
                );
            }

            return TransportResult::delivered($details, preg_match(self::MESSAGE_ID_PATTERN, $id) === 1 ? $id : null);
        }

        return $this->refused($response, $details, $credentials);
    }

    /**
     * Ask Amazon SES how the account is set up: `GetAccount`. No mail is sent. The result says whether sending is on and
     * whether the account is in the sandbox.
     *
     * @since 1.4.0
     * @param array{access_key_id: string, secret_access_key: string} $credentials
     * @return array{ok: bool, message: string, failure: ?FailureClass}
     */
    public function probe(string $region, array $credentials, ?\DateTimeImmutable $now = null): array
    {
        $host = SesRegions::apiHost($region);
        if ($host === null) {
            /* translators: %s: the region code. */
            return ['ok' => false, 'message' => sprintf(__('Amazon SES has no endpoint in the region "%s". Choose another region.', 'maze-smtp'), $region), 'failure' => FailureClass::Config];
        }

        $url      = 'https://' . $host . self::ACCOUNT_PATH;
        $response = $this->http->get($url, [
            'timeout' => self::TIMEOUT,
            'headers' => $this->signed('GET', $url, [], '', $region, $credentials, $now),
        ]);

        if ($response->failed()) {
            /* translators: %s: the reason Amazon SES gave for the failure, with any key removed. */
            $message = sprintf(__('Could not reach Amazon SES: %s', 'maze-smtp'), $this->scrub((string) $response->error, $credentials));

            return ['ok' => false, 'message' => $message, 'failure' => FailureClass::Connection];
        }

        if (!$response->successful()) {
            $refused = $this->refused($response, '', $credentials);

            return ['ok' => false, 'message' => (string) $refused->error, 'failure' => $refused->failure];
        }

        $json    = $response->json();
        $enabled = ($json['SendingEnabled'] ?? false) === true;
        $prod    = ($json['ProductionAccessEnabled'] ?? false) === true;
        $sendLimits   = is_array($json['SendQuota'] ?? null) ? $json['SendQuota'] : [];

        if (!$enabled) {
            return ['ok' => false, 'message' => __('Amazon SES accepts the keys, but sending is turned off for this account in this region.', 'maze-smtp'), 'failure' => FailureClass::Config];
        }

        $message = $prod
            ? __('Amazon SES accepts the keys and sending is enabled. The account has production access.', 'maze-smtp')
            : __('Amazon SES accepts the keys and sending is enabled. The account is in the sandbox: each recipient must be verified.', 'maze-smtp');

        if (isset($sendLimits['Max24HourSend']) && is_numeric($sendLimits['Max24HourSend'])) {
            /* translators: %d: messages allowed in 24 hours. */
            $message .= ' ' . sprintf(__('Daily sending limit: %d messages.', 'maze-smtp'), (int) $sendLimits['Max24HourSend']);
        }

        return ['ok' => true, 'message' => $message, 'failure' => null];
    }

    /**
     * The failure class and the hint for an Amazon SES refusal. The error type decides it: the HTTP status alone does not.
     *
     * @since 1.4.0
     * @return array{0: FailureClass, 1: string} The class and the hint shown after the reply ('' when there is none).
     */
    public function classify(int $status, string $type, string $message): array
    {
        $unverified = (bool) preg_match('/not verified|sandbox/i', $message);

        return match (true) {
            $status === 401 || $status === 403 || in_array($type, self::AUTH_TYPES, true) => [FailureClass::Auth, __('Check the access key ID and the secret access key, and the IAM permissions: ses:SendEmail to send, ses:GetAccount to check.', 'maze-smtp')],
            $status === 429, in_array($type, [...self::THROTTLE_TYPES, 'LimitExceededException'], true)
                => [FailureClass::RateLimited, ''],
            in_array($type, self::VALIDATION_TYPES, true) => [FailureClass::ContentRejected, __('Amazon SES rejected a field of the request. Check the sender address, the configuration set name and the message.', 'maze-smtp')],
            $type === 'MessageRejected' && $unverified => [FailureClass::Config, __('The sender or a recipient is not verified in Amazon SES. In the SES sandbox, verify each recipient or request production access.', 'maze-smtp')],
            $type === 'MessageRejected'                => [FailureClass::ContentRejected, ''],
            $type === 'MailFromDomainNotVerifiedException' => [FailureClass::Config, __('Amazon SES says the sending domain is not verified in this region. Verify the sending identity in the region this connection uses. If you set a custom MAIL FROM domain, check its MX record.', 'maze-smtp')],
            in_array($type, ['AccountSuspendedException', 'SendingPausedException'], true) => [FailureClass::Config, __('Amazon SES has stopped sending for this account. Check the account status in the SES console.', 'maze-smtp')],
            $status === 404 || $type === 'NotFoundException' => [FailureClass::Config, __('Amazon SES could not find a resource this request names. Check the region and the configuration set name.', 'maze-smtp')],
            $type === 'BadRequestException' || $status === 400 => [FailureClass::ContentRejected, ''],
            $status >= 500 => [FailureClass::Server, ''],
            default => [FailureClass::Unknown, ''],
        };
    }

    /**
     * The result of a refusal: the class, the reply, the hint and the status.
     *
     * @param array{access_key_id: string, secret_access_key: string} $credentials
     */
    protected function refused(HttpResponse $response, string $details, array $credentials): TransportResult
    {
        $type    = $this->errorType($response);
        $said    = $this->reply($response, $credentials);
        $message = $this->message($response, $credentials);
        [$failure, $hint] = $this->classify($response->status, $type, $message);

        $error = $message !== ''
            /* translators: 1: HTTP status code, 2: Amazon SES's reply. */
            ? sprintf(__('Amazon SES refused the message (HTTP %1$d): %2$s', 'maze-smtp'), $response->status, $message)
            /* translators: %d: HTTP status code. */
            : sprintf(__('Amazon SES refused the message (HTTP %d).', 'maze-smtp'), $response->status);

        $details = trim($details . ($said !== '' ? "\n" . $said : ''));

        // The named error is the code when Amazon SES gives one (it is in the header or the body); the HTTP status is
        // in the error text and the details, so both reach the delivery history.
        $code = $type !== '' ? $type : (string) $response->status;

        return TransportResult::failed($failure, $hint !== '' ? $error . ' ' . $hint : $error, $code, $details);
    }

    /**
     * The signed headers of one request: `Content-Type` as given, `Authorization` and `X-Amz-Date` from {@see AwsSigV4}.
     *
     * @param array<string, string> $headers
     * @param array{access_key_id: string, secret_access_key: string} $credentials
     * @return array<string, string>
     */
    protected function signed(string $method, string $url, array $headers, string $body, string $region, array $credentials, ?\DateTimeImmutable $now): array
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $headers + AwsSigV4::sign(
            $method,
            $url,
            $headers,
            $body,
            $region,
            self::SERVICE,
            $credentials['access_key_id'],
            $credentials['secret_access_key'],
            $now,
        );
    }

    /**
     * The error type name: the `x-amzn-errortype` header, else the body's `__type`, without the suffix AWS appends.
     */
    protected function errorType(HttpResponse $response): string
    {
        $name = $response->header('x-amzn-errortype');
        if ($name === '') {
            $json = $response->json();
            $name = is_string($json['__type'] ?? null) ? $json['__type'] : '';
        }

        // "AccessDeniedException:http://..." (the header) or "com.amazonaws.sesv2#AccessDeniedException" (the body): the
        // name is what follows the last "#" and precedes the first ":".
        $name = explode(':', $name, 2)[0];
        $hash = strrpos($name, '#');

        return trim($hash === false ? $name : substr($name, $hash + 1));
    }

    /**
     * Amazon SES's own message, from the JSON body (`message`, or `Message` in some replies), with credentials masked.
     *
     * @param array{access_key_id: string, secret_access_key: string} $credentials
     */
    protected function message(HttpResponse $response, array $credentials): string
    {
        $json = $response->json();
        $text = $json['message'] ?? $json['Message'] ?? null;

        return is_string($text) ? trim(mb_strcut($this->scrub($text, $credentials), 0, 300, 'UTF-8')) : '';
    }

    /**
     * The reply, with credentials masked, then trimmed to the limit. Amazon SES can echo the request's signature in an
     * error (for example `IncompleteSignature`), so the reply is scrubbed before it is kept.
     *
     * @param array{access_key_id: string, secret_access_key: string} $credentials
     */
    protected function reply(HttpResponse $response, array $credentials): string
    {
        return trim(mb_strcut($this->scrub($response->body, $credentials), 0, self::REPLY_LIMIT, 'UTF-8'));
    }

    /**
     * The text with every credential masked: the access key ID and the secret as given, JSON-escaped and URL-encoded; any
     * AWS access key ID; the signed `Authorization` value; and the signature and credential scope in it.
     *
     * @param array{access_key_id: string, secret_access_key: string} $credentials
     */
    protected function scrub(string $text, array $credentials): string
    {
        $secrets = [];
        foreach ([$credentials['access_key_id'], $credentials['secret_access_key']] as $secret) {
            if ($secret === '') {
                continue;
            }
            $secrets[] = $secret;
            $secrets[] = str_replace('/', '\/', $secret);
            $secrets[] = rawurlencode($secret);
        }

        $masked = str_replace($secrets, self::MASK, $text);
        $masked = preg_replace('/AWS4-HMAC-SHA256[^"\r\n]*/i', self::MASK, $masked) ?? $masked;
        $masked = preg_replace('/Credential=[^\s,"]+/i', 'Credential=' . self::MASK, $masked) ?? $masked;
        $masked = preg_replace('/Signature=[0-9a-f]+/i', 'Signature=' . self::MASK, $masked) ?? $masked;

        return preg_replace('/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/', self::MASK, $masked) ?? $masked;
    }
}
