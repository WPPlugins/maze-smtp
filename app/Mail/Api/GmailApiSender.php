<?php
/**
 * Sends a raw MIME message through the Gmail API.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Api;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Mail\NetworkFailure;
use MazeSmtp\Mail\Redactor;
use MazeSmtp\OAuth\OAuthConnectionState;
use MazeSmtp\OAuth\GoogleOAuth;
use MazeSmtp\OAuth\OAuthErrorClassifier;
use MazeSmtp\Support\Http\HttpClient;

/**
 * Posts the message to `users.messages.send`, base64url-encoded as the API requires. The access token is refreshed
 * first when it is missing or within five minutes of expiring. The refreshed tokens come back in the outcome, so the
 * caller can store them.
 *
 * @since 1.2.0
 */
final class GmailApiSender
{
    public const ENDPOINT = 'https://gmail.googleapis.com/gmail/v1/users/me/messages/send';

    public function __construct(
        protected HttpClient $http,
        protected GoogleOAuth $oauth,
    ) {
    }

    /**
     * @since 1.2.0
     * @param array{client_id: string, client_secret: string, access_token: string, refresh_token: string, token_expires_at: int} $credentials
     * @return array{ok: bool, failure: ?FailureClass, message: string, details: string, id: ?string, tokens: ?array<string, mixed>, refresh_error: ?array{code: string, message: string}}
     */
    public function send(array $credentials, string $rawMime, ?int $now = null): array
    {
        $now          = $now ?? time();
        $tokens       = null;
        $refreshError = null;
        $token        = $credentials['access_token'];
        $expiresAt    = $credentials['token_expires_at'];

        $needsRefresh = $token === '' || $expiresAt <= 0 || $expiresAt - OAuthConnectionState::REFRESH_LEEWAY <= $now;
        if ($needsRefresh) {
            $refreshed = $this->refresh($credentials);
            if ($refreshed['ok'] === false) {
                // The lifecycle hears about the refusal either way. An access token that is still valid can carry the message.
                $refreshError = ['code' => $refreshed['code'], 'message' => $refreshed['message']];
                if ($token === '' || $expiresAt <= $now) {
                    $failure = OAuthErrorClassifier::classify($refreshed['code'], $refreshed['message'])['failure'];

                    return $this->failure($failure, $refreshed['message'], 'Gmail API: token refresh', $refreshError);
                }
            } else {
                $tokens = $refreshed['tokens'];
                $token  = (string) $tokens['access_token'];
            }
        }

        $response = $this->http->post(self::ENDPOINT, [
            'timeout' => 30,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json',
            ],
            'body'    => (string) json_encode(['raw' => rtrim(strtr(base64_encode($rawMime), '+/', '-_'), '=')]),
        ]);

        $details = 'POST ' . self::ENDPOINT . "\nHTTP " . $response->status;

        if ($response->failed()) {
            $error = $this->scrub((string) $response->error, $credentials);

            return $this->result(false, NetworkFailure::outcome($error), NetworkFailure::explain('Gmail', $error), $details, null, $tokens, $refreshError);
        }

        if (!$response->successful()) {
            $body    = $response->json();
            $reason  = is_array($body['error'] ?? null) && is_string($body['error']['message'] ?? null) ? $body['error']['message'] : '';
            // A provider or proxy may echo a credential back: it is removed before the result is logged or shown.
            $message = $this->scrub(sprintf('Gmail refused the message (HTTP %d)', $response->status) . ($reason !== '' ? ': ' . mb_substr($reason, 0, 300) : '.'), $credentials);

            return $this->result(false, $this->classify($response->status, $reason), $message, $details, null, $tokens, $refreshError);
        }

        $body = $response->json();
        $id   = is_string($body['id'] ?? null) && $body['id'] !== '' ? $body['id'] : null;

        return $this->result(true, null, 'Sent.', $details, $id, $tokens, $refreshError);
    }

    /**
     * @param array{client_id: string, client_secret: string, access_token: string, refresh_token: string, token_expires_at: int} $credentials
     * @return array{ok: true, tokens: array<string, mixed>, code: string, message: string}|array{ok: false, code: string, message: string}
     */
    private function refresh(array $credentials): array
    {
        if ($credentials['refresh_token'] === '' || $credentials['client_id'] === '' || $credentials['client_secret'] === '') {
            return ['ok' => false, 'code' => OAuthErrorClassifier::INVALID_GRANT, 'message' => __('The Google sign-in is incomplete. Connect with Google again.', 'maze-smtp')];
        }

        $outcome = $this->oauth->refresh($credentials['client_id'], $credentials['client_secret'], $credentials['refresh_token']);
        if ($outcome['ok'] === false) {
            return ['ok' => false, 'code' => $outcome['code'], 'message' => $outcome['message']];
        }

        if ($outcome['tokens']['refresh_token'] === '') {
            $outcome['tokens']['refresh_token'] = $credentials['refresh_token'];
        }

        return ['ok' => true, 'tokens' => $outcome['tokens'], 'code' => '', 'message' => ''];
    }

    /**
     * Gmail's own reply for a refused send: a sign-in problem, a rate limit, a bad recipient, or a server outage.
     */
    private function classify(int $status, string $reason): FailureClass
    {
        return match (true) {
            $status === 401 => FailureClass::Auth,
            $status === 403 && preg_match('/rate.?limit|daily.?limit/i', $reason) === 1 => FailureClass::RateLimited,
            $status === 403 => FailureClass::Auth,
            $status === 404 => FailureClass::Config,
            $status === 429 => FailureClass::RateLimited,
            $status === 400 && preg_match('/recipient|to header|invalid address/i', $reason) === 1 => FailureClass::RecipientRejected,
            $status === 400 => FailureClass::ContentRejected,
            $status >= 500  => FailureClass::Server,
            default         => FailureClass::Unknown,
        };
    }

    /**
     * @param array{code: string, message: string}|null $refreshError
     * @return array{ok: bool, failure: ?FailureClass, message: string, details: string, id: ?string, tokens: ?array<string, mixed>, refresh_error: ?array{code: string, message: string}}
     */
    private function failure(FailureClass $failure, string $message, string $details, ?array $refreshError): array
    {
        return $this->result(false, $failure, $message, $details, null, null, $refreshError);
    }

    /**
     * @param array<string, mixed>|null $tokens
     * @param array{code: string, message: string}|null $refreshError
     * @return array{ok: bool, failure: ?FailureClass, message: string, details: string, id: ?string, tokens: ?array<string, mixed>, refresh_error: ?array{code: string, message: string}}
     */
    private function result(bool $ok, ?FailureClass $failure, string $message, string $details, ?string $id, ?array $tokens, ?array $refreshError = null): array
    {
        return [
            'ok'            => $ok,
            'failure'       => $failure,
            'message'       => $message,
            'details'       => $details,
            'id'            => $id,
            'tokens'        => $tokens,
            'refresh_error' => $refreshError,
        ];
    }

    /**
     * @param array{client_id: string, client_secret: string, access_token: string, refresh_token: string, token_expires_at: int} $credentials
     */
    private function scrub(string $text, array $credentials): string
    {
        foreach ([$credentials['access_token'], $credentials['refresh_token'], $credentials['client_secret']] as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, Redactor::MASK, $text);
            }
        }

        return $text;
    }
}
