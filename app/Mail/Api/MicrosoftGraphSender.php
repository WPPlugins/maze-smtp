<?php
/**
 * Sends a message through Microsoft Graph's `sendMail`.
 *
 * @package MazeSmtp
 * @since   1.3.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Api;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Mail\NetworkFailure;
use MazeSmtp\Mail\Redactor;
use MazeSmtp\OAuth\MicrosoftOAuth;
use MazeSmtp\OAuth\OAuthConnectionState;
use MazeSmtp\OAuth\OAuthErrorClassifier;
use MazeSmtp\Support\Http\HttpClient;
use MazeSmtp\Support\Http\HttpResponse;

/**
 * BooleanSMTP's delegated send, rebuilt (decision 010, plan 004 choice 7):
 *
 * - The token is refreshed first when it is missing or due (the shared five-minute leeway).
 * - A message with attachments goes as MIME. Any other message goes as JSON with `saveToSentItems`, and a JSON failure
 *   is retried once as MIME.
 * - The path is `/me/sendMail`, or `/users/{from}/sendMail` when the connection sends from a shared mailbox.
 * - A 401 forces one refresh and one retry.
 * - After a failed send, `/me` is read once, only to explain the failure. It never decides the outcome.
 *
 * The inline JSON limit is about 4 MB. A larger message fails with Graph's own reply and is not split.
 *
 * @since 1.3.0
 */
final class MicrosoftGraphSender
{
    public const GRAPH = 'https://graph.microsoft.com/v1.0';

    public function __construct(
        protected HttpClient $http,
        protected MicrosoftOAuth $oauth,
    ) {
    }

    /**
     * @since 1.3.0
     * @param array{tenant: string, client_id: string, client_secret: string, access_token: string, refresh_token: string, token_expires_at: int, from_email: string, shared_mailbox: bool} $credentials
     * @return array{ok: bool, failure: ?FailureClass, message: string, details: string, id: ?string, tokens: ?array<string, mixed>, refresh_error: ?array{code: string, message: string}}
     */
    public function send(array $credentials, GraphMailMessage $message, ?int $now = null): array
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
                // The lifecycle hears about the refusal either way. A token that is still valid can carry the message.
                $refreshError = ['code' => $refreshed['code'], 'message' => $refreshed['message']];
                if ($token === '' || $expiresAt <= $now) {
                    $failure = OAuthErrorClassifier::classify($refreshed['code'], $refreshed['message'])['failure'];

                    return $this->result(false, $failure, $refreshed['message'], 'Microsoft Graph: token refresh', null, null, $refreshError);
                }
            } else {
                $tokens = $refreshed['tokens'];
                $token  = (string) $tokens['access_token'];
            }
        }

        $path   = $this->sendPath($credentials);
        $result = null;

        if (($message->hasAttachments || $message->needsMime) && $message->mime !== '') {
            $result = $this->postMime($credentials, $path, $message->mime, $token, $tokens, $refreshError);
        } else {
            $json = $this->postJson($credentials, $path, $message, $token, $tokens, $refreshError);
            // A refused JSON form is retried once as MIME, as BooleanSMTP does. Only a definitive refusal qualifies: after a
            // timeout or a server error the provider may already have accepted the message, and a second request would
            // send it twice.
            if ($json['ok'] === true || $message->mime === '' || $json['definitive'] !== true) {
                $result = $json;
            } else {
                $result = $this->postMime($credentials, $path, $message->mime, $json['token'], $json['tokens'], $json['refresh_error']);
            }
        }

        unset($result['token']);

        return $result;
    }

    /**
     * The path of `sendMail` for the connection: its own mailbox, or a shared one when the connection says so.
     *
     * @param array{from_email: string, shared_mailbox: bool} $credentials
     */
    public function sendPath(array $credentials): string
    {
        $mailbox = trim($credentials['from_email']);
        if ($credentials['shared_mailbox'] && $mailbox !== '') {
            return '/users/' . rawurlencode($mailbox) . '/sendMail';
        }

        return '/me/sendMail';
    }

    /**
     * @param array{tenant: string, client_id: string, client_secret: string, access_token: string, refresh_token: string, token_expires_at: int, from_email: string, shared_mailbox: bool} $credentials
     * @param array<string, mixed>|null $tokens
     * @param array{code: string, message: string}|null $refreshError
     * @return array{ok: bool, failure: ?FailureClass, message: string, details: string, id: ?string, tokens: ?array<string, mixed>, refresh_error: ?array{code: string, message: string}, token: string, definitive: bool}
     */
    private function postJson(array $credentials, string $path, GraphMailMessage $message, string $token, ?array $tokens, ?array $refreshError): array
    {
        $body = (string) json_encode(['saveToSentItems' => true, 'message' => $message->toGraphJson()]);

        return $this->post($credentials, $path, $body, 'application/json', $token, $tokens, $refreshError, 'JSON');
    }

    /**
     * @param array{tenant: string, client_id: string, client_secret: string, access_token: string, refresh_token: string, token_expires_at: int, from_email: string, shared_mailbox: bool} $credentials
     * @param array<string, mixed>|null $tokens
     * @param array{code: string, message: string}|null $refreshError
     * @return array{ok: bool, failure: ?FailureClass, message: string, details: string, id: ?string, tokens: ?array<string, mixed>, refresh_error: ?array{code: string, message: string}, token: string, definitive: bool}
     */
    private function postMime(array $credentials, string $path, string $mime, string $token, ?array $tokens, ?array $refreshError): array
    {
        // Graph reads a MIME message from base64 text, in the form PHPMailer's own encoding uses.
        $body = chunk_split(base64_encode($mime), 76, "\n");

        return $this->post($credentials, $path, $body, 'text/plain', $token, $tokens, $refreshError, 'MIME');
    }

    /**
     * One POST to `sendMail`. A 401 forces one refresh and one retry. The outcome carries the token in use, so a
     * fallback request reuses it.
     *
     * @param array{tenant: string, client_id: string, client_secret: string, access_token: string, refresh_token: string, token_expires_at: int, from_email: string, shared_mailbox: bool} $credentials
     * @param array<string, mixed>|null $tokens
     * @param array{code: string, message: string}|null $refreshError
     * @return array{ok: bool, failure: ?FailureClass, message: string, details: string, id: ?string, tokens: ?array<string, mixed>, refresh_error: ?array{code: string, message: string}, token: string, definitive: bool}
     */
    private function post(array $credentials, string $path, string $body, string $contentType, string $token, ?array $tokens, ?array $refreshError, string $stage): array
    {
        $url      = self::GRAPH . $path;
        $response = $this->request($url, $body, $contentType, $token);

        if ($response->status === 401 && $credentials['refresh_token'] !== '') {
            $refreshed = $this->refresh($credentials);
            if ($refreshed['ok'] === true) {
                $tokens = $refreshed['tokens'];
                $token  = (string) $tokens['access_token'];
                $response = $this->request($url, $body, $contentType, $token);
            } else {
                $refreshError = ['code' => $refreshed['code'], 'message' => $refreshed['message']];
            }
        }

        $details = sprintf('POST %s (%s)' . "\n" . 'HTTP %s', $path, $stage, $response->status === 0 ? 'no response' : (string) $response->status);

        if ($response->failed()) {
            $error = $this->scrub((string) $response->error, [$token, $credentials['refresh_token'], $credentials['client_secret']]);

            return $this->result(false, NetworkFailure::outcome($error), NetworkFailure::explain('Microsoft Graph', $error), $details, null, $tokens, $refreshError, $token);
        }

        if ($response->successful()) {
            return $this->result(true, null, 'Sent.', $details, null, $tokens, $refreshError, $token);
        }

        $error   = $this->graphError($response);
        $message = sprintf('Microsoft Graph refused the message (HTTP %d)', $response->status)
            . ($error['message'] !== '' ? ': ' . mb_substr($error['message'], 0, 300) : '.');
        // A provider or proxy may echo a credential back: it is removed before the result is logged or shown.
        $message = $this->scrub($message, [$token, $credentials['refresh_token'], $credentials['client_secret']]);
        $details = $this->scrub($details, [$token]);

        if ($response->status === 401) {
            $message .= ' ' . $this->diagnose($token);
        }

        return $this->result(false, $this->classify($response->status, $error['code']), trim($message), $details, null, $tokens, $refreshError, $token, $this->definitiveRefusal($response->status));
    }

    /**
     * A 4xx reply other than an authorisation, throttling or timeout answer: the provider read the request and did not accept it.
     */
    private function definitiveRefusal(int $status): bool
    {
        return $status >= 400 && $status < 500 && !in_array($status, [401, 403, 429], true);
    }

    /**
     * @param list<string> $secrets
     */
    private function scrub(string $text, array $secrets): string
    {
        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, Redactor::MASK, $text);
            }
        }

        return $text;
    }

    private function request(string $url, string $body, string $contentType, string $token): HttpResponse
    {
        return $this->http->post($url, [
            'timeout' => 30,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => $contentType,
            ],
            'body'    => $body,
        ]);
    }

    /**
     * Refreshes the token. Microsoft may return a new refresh token; when it does not, the stored one is kept.
     *
     * @param array{tenant: string, client_id: string, client_secret: string, refresh_token: string} $credentials
     * @return array{ok: true, tokens: array<string, mixed>, code: string, message: string}|array{ok: false, code: string, message: string}
     */
    private function refresh(array $credentials): array
    {
        if ($credentials['refresh_token'] === '' || $credentials['client_id'] === '' || $credentials['client_secret'] === '') {
            return ['ok' => false, 'code' => OAuthErrorClassifier::INVALID_GRANT, 'message' => __('The Microsoft sign-in is incomplete. Connect with Microsoft again.', 'maze-smtp')];
        }

        $outcome = $this->oauth->refresh($credentials['tenant'], $credentials['client_id'], $credentials['client_secret'], $credentials['refresh_token']);
        if ($outcome['ok'] === false) {
            return ['ok' => false, 'code' => $outcome['code'], 'message' => $outcome['message']];
        }

        if ($outcome['tokens']['refresh_token'] === '') {
            $outcome['tokens']['refresh_token'] = $credentials['refresh_token'];
        }

        return ['ok' => true, 'tokens' => $outcome['tokens'], 'code' => '', 'message' => ''];
    }

    /**
     * Graph's own error: `{"error": {"code": ..., "message": ...}}`.
     *
     * @return array{code: string, message: string}
     */
    private function graphError(HttpResponse $response): array
    {
        $body  = $response->json();
        $error = is_array($body['error'] ?? null) ? $body['error'] : [];

        return [
            'code'    => is_string($error['code'] ?? null) ? $error['code'] : '',
            'message' => is_string($error['message'] ?? null) ? trim($error['message']) : '',
        ];
    }

    /**
     * Graph's error code decides the class. Only a sign-in refusal (401) can pause a connection, and only the refresh
     * outcome does that, so a permission or mailbox refusal (403, 404) is Config and does not pause.
     */
    private function classify(int $status, string $code): FailureClass
    {
        return match (true) {
            $status === 401                                                => FailureClass::Auth,
            $code === 'ErrorInvalidRecipients'                             => FailureClass::RecipientRejected,
            $status === 429                                                => FailureClass::RateLimited,
            in_array($code, ['ErrorSendAsDenied', 'ErrorAccessDenied', 'ErrorMailboxNotFound', 'ErrorNonExistentMailboxes'], true),
                $status === 403, $status === 404                           => FailureClass::Config,
            $status === 400                                                => FailureClass::ContentRejected,
            $status >= 500                                                 => FailureClass::Server,
            default                                                        => FailureClass::Unknown,
        };
    }

    /**
     * Reads `/me` once after a 401 to say what went wrong. It explains the failure and never decides it.
     */
    private function diagnose(string $token): string
    {
        $profile = $this->http->get(self::GRAPH . '/me?$select=mail,userPrincipalName', [
            'timeout' => 20,
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'],
        ]);

        if ($profile->failed()) {
            return '';
        }

        if ($profile->status === 401) {
            return __('Microsoft also refused the token when read back. Connect with Microsoft again, and check the app\'s permissions.', 'maze-smtp');
        }

        if (!$profile->successful()) {
            return '';
        }

        $body = $profile->json();
        $mail = trim((string) ($body['mail'] ?? ''));
        $upn  = trim((string) ($body['userPrincipalName'] ?? ''));

        if ($mail === '' && str_contains($upn, '#EXT#')) {
            return __('The signed-in account is a guest in this tenant and has no mailbox here. Sign in with a mailbox in this tenant.', 'maze-smtp');
        }

        if ($mail === '') {
            return __('The signed-in Microsoft account has no mailbox address. Sign in with an account that has a mailbox, and set From to that mailbox.', 'maze-smtp');
        }

        return '';
    }

    /**
     * @param array{code: string, message: string}|null $refreshError
     * @param array<string, mixed>|null $tokens
     * @return array{ok: bool, failure: ?FailureClass, message: string, details: string, id: ?string, tokens: ?array<string, mixed>, refresh_error: ?array{code: string, message: string}, token: string, definitive: bool}
     */
    private function result(bool $ok, ?FailureClass $failure, string $message, string $details, ?string $id, ?array $tokens, ?array $refreshError, string $token = '', bool $definitive = false): array
    {
        return [
            'ok'            => $ok,
            'failure'       => $failure,
            'message'       => $message,
            'details'       => $details,
            'id'            => $id,
            'tokens'        => $tokens,
            'refresh_error' => $refreshError,
            'token'         => $token,
            'definitive'    => $definitive,
        ];
    }
}
