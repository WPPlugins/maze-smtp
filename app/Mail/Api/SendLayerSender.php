<?php
/**
 * SendLayer transactional email API.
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
use Throwable;

final class SendLayerSender
{
    // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- SendLayer API endpoint, not a frontend asset.
    private const API = 'https://console.sendlayer.com/api/v1';

    /** Allow time to upload base64 attachments on slower connections. */
    private const SEND_TIMEOUT = 60;

    public function __construct(private HttpClient $http)
    {
    }

    public function check(string $apiKey): TransportResult
    {
        try {
            $response = $this->http->get(self::API . '/webhooks', [
                'headers' => ['Authorization' => 'Bearer ' . $apiKey, 'Accept' => 'application/json'],
            ]);
            $reply = json_decode($response->body);
            $errors = $reply->Errors ?? null;
            $code   = $this->errorCode($errors);

            if (in_array($code, [1, 12, 13], true) || $response->status === 401) {
                return TransportResult::failed(FailureClass::Auth, __('SendLayer refused the API key. Check the key for your authorized domain.', 'maze-smtp'));
            }
            if ($response->status === 200 && is_array($reply->Webhooks ?? null) && ($errors === null || $errors === [])) {
                return TransportResult::delivered(__('SendLayer accepted the API key. Send a test email to check your sender address and delivery.', 'maze-smtp'));
            }
        } catch (Throwable) {
            // The check is read-only, and an exception cannot establish a credential verdict.
        }

        return TransportResult::failed(FailureClass::Unknown, __('SendLayer did not confirm the API key check. Check connectivity and try again.', 'maze-smtp'));
    }

    /** @param array<string, mixed> $message */
    public function send(string $apiKey, array $message, string $details): TransportResult
    {
        $body = json_encode($message);
        if ($body === false) {
            return TransportResult::failed(FailureClass::ContentRejected, __('The email contains text that could not be encoded for SendLayer.', 'maze-smtp'), '', $details);
        }

        try {
            $response = $this->http->post(self::API . '/email', [
                'timeout' => self::SEND_TIMEOUT,
                'headers' => [
                    'Authorization' => 'Bearer ' . $apiKey,
                    'Accept'        => 'application/json',
                    'Content-Type'  => 'application/json',
                ],
                'body' => $body,
            ]);
        } catch (Throwable) {
            return $this->unknown('', $details);
        }

        if ($response->failed()) {
            if ($this->failedBeforeSend((string) $response->error)) {
                return TransportResult::failed(FailureClass::Connection, __('Could not connect to SendLayer. Check DNS, connectivity and TLS on this site.', 'maze-smtp'), '', $details);
            }

            return $this->unknown('', $details);
        }

        $status  = $response->status;
        $details = trim($details . "\nHTTP " . $status);
        $reply   = json_decode($response->body);
        $id      = $reply->MessageID ?? null;
        $errors  = $reply->Errors ?? null;

        if ($id !== null && $id !== '') {
            if (is_string($id) && $status === 200 && ($errors === null || $errors === [])
                && preg_match('/\A[A-Za-z0-9._:-]{1,255}\z/', $id) === 1 && !str_contains($id, $apiKey)
            ) {
                return TransportResult::delivered($details . "\n" . __('Accepted by SendLayer.', 'maze-smtp'), $id);
            }

            return $this->unknown((string) $status, $details);
        }

        // A gateway or incomplete response can follow an accepted message.
        if ($status !== 200 && ($status < 400 || $status >= 500 || $status === 408)) {
            return $this->unknown((string) $status, $details);
        }

        $code = $this->errorCode($errors);
        [$failure, $hint] = match (true) {
            $status === 429, $code === 429 =>
                [FailureClass::RateLimited, __('SendLayer temporarily limited requests.', 'maze-smtp')],
            in_array($code, [1, 12, 13], true), $status === 401, $status === 403 =>
                [FailureClass::Auth, __('SendLayer refused the API key. Check the key for your authorized domain.', 'maze-smtp')],
            $code === 32 =>
                [FailureClass::Config, __('Authorize the sender domain in SendLayer before sending.', 'maze-smtp')],
            $code === 17 =>
                [FailureClass::Config, __('The SendLayer account reached its sending limit. Check your SendLayer plan.', 'maze-smtp')],
            $code === 14 =>
                [FailureClass::RecipientRejected, __('SendLayer refused a suppressed recipient. Check the domain’s suppression list.', 'maze-smtp')],
            in_array($code, [6, 7, 18, 19, 20, 21, 22, 24, 25, 26, 27, 28, 29, 30, 31], true) =>
                [FailureClass::RecipientRejected, __('SendLayer refused the email’s recipients. Check the addresses and recipient limits.', 'maze-smtp')],
            in_array($code, [2, 3, 23], true) =>
                [FailureClass::ContentRejected, __('SendLayer refused the sender. Check the From address and authorized domain.', 'maze-smtp')],
            $status === 413 =>
                [FailureClass::ContentRejected, __('SendLayer refused the message size. Check the body and attachments.', 'maze-smtp')],
            $code !== null, in_array($status, [400, 404, 415, 422], true) =>
                [FailureClass::ContentRejected, __('SendLayer refused the email. Check its sender, body and attachments.', 'maze-smtp')],
            default => [FailureClass::OutcomeUnknown, ''],
        };

        if ($failure === FailureClass::OutcomeUnknown) {
            return $this->unknown((string) $status, $details);
        }

        // SendLayer supplies free-form errors. Use only local text and a recognized numeric code.
        return TransportResult::failed($failure, $hint, (string) ($code ?? $status), $details);
    }

    private function failedBeforeSend(string $error): bool
    {
        if (preg_match('/\AcURL error (\d+)\b/i', $error, $match) === 1) {
            return in_array((int) $match[1], [6, 7, 35, 60], true);
        }

        // Some WordPress HTTP transports supply only the DNS, connection or TLS failure text.
        return preg_match(
            '/\A(?:could not resolve host:|failed to connect to |couldn\'t connect to server\b|connection refused\b'
                . '|ssl connect error\b|ssl certificate problem:|stream_socket_client\(\): )/i',
            $error,
        ) === 1;
    }

    private function errorCode(mixed $errors): ?int
    {
        if (!is_array($errors) || $errors === []) {
            return null;
        }

        $codes = [];
        foreach ($errors as $error) {
            $code = $error->Code ?? null;
            if (!is_int($code) || !(($code >= 1 && $code <= 32) || in_array($code, [404, 422, 429], true))) {
                return null;
            }
            $codes[$code] = true;
        }

        return count($codes) === 1 ? array_key_first($codes) : null;
    }

    private function unknown(string $code, string $details): TransportResult
    {
        return TransportResult::failed(
            FailureClass::OutcomeUnknown,
            __('SendLayer did not confirm whether it accepted this email. Check the SendLayer email log before sending it again.', 'maze-smtp'),
            $code,
            $details,
        );
    }
}
