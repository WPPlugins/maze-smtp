<?php
/**
 * Brevo transactional email API.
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
use stdClass;
use Throwable;

final class BrevoSender
{
    private const ENDPOINT = 'https://api.brevo.com/v3/smtp/email';

    public function __construct(private HttpClient $http)
    {
    }

    /** @param array<string, mixed> $message */
    public function send(string $apiKey, array $message, string $details = ''): TransportResult
    {
        $body = json_encode($message);
        if ($body === false) {
            return TransportResult::failed(FailureClass::ContentRejected, __('The email contains text that could not be encoded for Brevo.', 'maze-smtp'), '', $details);
        }

        try {
            $response = $this->http->post(self::ENDPOINT, [
                'headers' => ['api-key' => $apiKey, 'Content-Type' => 'application/json', 'Accept' => 'application/json'],
                'body'    => $body,
            ]);
        } catch (Throwable) {
            return $this->unknown('', $details);
        }

        if ($response->failed()) {
            $error = (string) $response->error;
            if (preg_match('/\bcURL error (6|7|35|60)\b/i', $error) === 1) {
                return TransportResult::failed(FailureClass::Connection, __('Could not connect to Brevo. Check DNS, connectivity and TLS on this site.', 'maze-smtp'), '', $details);
            }

            return $this->unknown('', $details);
        }

        $status  = (string) $response->status;
        $details = trim($details . "\nHTTP " . $status);
        $reply   = json_decode($response->body);

        if ($response->status === 201 && $reply instanceof stdClass && $this->isSuccess($reply)) {
            $id = $reply->messageId ?? null;
            $id = is_string($id) && preg_match('/\A[!-~]{1,255}\z/', $id) === 1 && $this->scrub($id, $apiKey) === $id
                ? $id
                : null;

            $message = $id !== null
                ? __('Accepted by Brevo.', 'maze-smtp')
                : __('Accepted by Brevo. The provider message ID is unavailable.', 'maze-smtp');

            return TransportResult::delivered($details . "\n" . $message, $id);
        }

        if ($response->status < 400 || $response->status === 408 || $response->status >= 500) {
            return $this->unknown($status, $details);
        }

        return $this->refusal($response, $reply instanceof stdClass ? $reply : new stdClass(), $apiKey, $details);
    }

    private function isSuccess(stdClass $reply): bool
    {
        // Brevo's 201 response has no required fields. An empty JSON object satisfies it, unlike an empty body.
        return (array) $reply === [] || (
            (property_exists($reply, 'messageId') || property_exists($reply, 'messageIds'))
            && !property_exists($reply, 'code')
            && !property_exists($reply, 'message')
            && !property_exists($reply, 'error')
            && !property_exists($reply, 'errors')
            && ($reply->success ?? true) === true
        );
    }

    private function refusal(HttpResponse $response, stdClass $reply, string $apiKey, string $details): TransportResult
    {
        $code = is_string($reply->code ?? null) ? $reply->code : '';
        $said = is_string($reply->message ?? null) ? $reply->message : '';
        $description = strtolower($code . ' ' . $said);
        [$failure, $hint] = match (true) {
            $response->status === 429 => [FailureClass::RateLimited, __('Brevo temporarily limited requests.', 'maze-smtp')],
            preg_match('/unauthori[sz]ed[_ -]ip|unknown ip|ip address .*not authori[sz]ed/', $description) === 1
                => [FailureClass::Auth, __('Authorize the outgoing IP address of this site in Brevo.', 'maze-smtp')],
            strtolower($code) === 'permission_denied',
            str_contains($description, 'access denied for resource'), str_contains($description, 'insufficient_permission')
                => [FailureClass::Auth, __('Give the Brevo key Transactional email → All permission.', 'maze-smtp')],
            $response->status === 401, $response->status === 403, str_contains($description, 'invalid api key')
                => [FailureClass::Auth, __('Check that the Brevo API key is valid and active and that this site’s IP is authorized.', 'maze-smtp')],
            $response->status === 402, preg_match('/credits|daily[_ -]limit|send[_ -]limit/', $description) === 1
                => [FailureClass::Config, __('Check the transactional email credits and limits on your Brevo account.', 'maze-smtp')],
            str_contains($description, 'not activated'), str_contains($description, 'not yet activated')
                => [FailureClass::Config, __('Activate transactional email in Brevo.', 'maze-smtp')],
            str_contains($description, 'sender') => [FailureClass::ContentRejected, __('Check the sender address and authenticated domain in Brevo.', 'maze-smtp')],
            default => [FailureClass::ContentRejected, __('Brevo refused the email. Check its recipients, content and attachments.', 'maze-smtp')],
        };

        $said = trim(Text::cutBytes($this->scrub($said, $apiKey), 600));
        $code = preg_match('/\A[a-z0-9_-]{1,64}\z/i', $code) === 1 && $this->scrub($code, $apiKey) === $code
            ? $code
            : (string) $response->status;
        $reset = $response->header('x-sib-ratelimit-reset');
        $wait  = $failure === FailureClass::RateLimited && preg_match('/\A[0-9]{1,9}\z/', $reset) === 1
            ? (int) $reset
            : null;

        return TransportResult::failed($failure, $said === '' ? $hint : $hint . ' ' . $said, $code, $details, $wait);
    }

    private function unknown(string $status, string $details): TransportResult
    {
        return TransportResult::failed(
            FailureClass::OutcomeUnknown,
            __('Brevo did not confirm whether it accepted this email. Check the Brevo transactional logs before sending it again.', 'maze-smtp'),
            $status,
            $details,
        );
    }

    private function scrub(string $text, string $apiKey): string
    {
        $text = str_replace([$apiKey, rawurlencode($apiKey), urlencode($apiKey)], '[redacted]', $text);

        return preg_replace('/\bxkeysib[-_][a-z0-9_-]+/i', '[redacted]', $text) ?? $text;
    }
}
