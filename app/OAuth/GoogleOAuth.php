<?php
/**
 * Talks to Google's consent and token endpoints.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\OAuth;

defined('ABSPATH') || exit;

use MazeSmtp\Support\Http\HttpClient;

/**
 * The consent request asks for `gmail.send` and, to show which account signed in, the `openid email` identity scopes.
 * No read scope is requested.
 *
 * Results are arrays so callers decide what to store and how to classify a failure:
 * `['ok' => true, 'tokens' => [...]]` or `['ok' => false, 'code' => ..., 'message' => ...]`.
 *
 * @since 1.2.0
 */
final class GoogleOAuth
{
    public const AUTHORIZE_ENDPOINT = 'https://accounts.google.com/o/oauth2/v2/auth';

    public const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';

    public const SCOPES = 'openid email https://www.googleapis.com/auth/gmail.send';

    public function __construct(protected HttpClient $http)
    {
    }

    /**
     * The address the owner's browser opens to grant access.
     *
     * @since 1.2.0
     */
    public function authorizeUrl(string $clientId, string $redirectUri, string $state): string
    {
        $query = [
            'client_id'     => $clientId,
            'redirect_uri'  => $redirectUri,
            'response_type' => 'code',
            'scope'         => self::SCOPES,
            'access_type'   => 'offline',
            'prompt'        => 'consent',
            'state'         => $state,
        ];

        return self::AUTHORIZE_ENDPOINT . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchange an authorization code for tokens.
     *
     * @since 1.2.0
     * @return array{ok: true, tokens: array<string, mixed>}|array{ok: false, code: string, message: string}
     */
    public function exchangeCode(string $clientId, string $clientSecret, string $code, string $redirectUri): array
    {
        $outcome = $this->token([
            'code'          => $code,
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri'  => $redirectUri,
            'grant_type'    => 'authorization_code',
        ]);

        if ($outcome['ok'] === true) {
            $account = OAuthAccountIdentity::fromGoogleIdToken((string) ($outcome['body']['id_token'] ?? ''));
            if ($account !== '') {
                $outcome['tokens']['oauth_account_email'] = $account;
            }
        }

        return $outcome['ok'] === true ? ['ok' => true, 'tokens' => $outcome['tokens']] : ['ok' => false, 'code' => $outcome['code'], 'message' => $outcome['message']];
    }

    /**
     * Get a new access token from a refresh token. Google usually keeps the same refresh token, and the caller keeps
     * the old one when the response carries none.
     *
     * @since 1.2.0
     * @return array{ok: true, tokens: array<string, mixed>}|array{ok: false, code: string, message: string}
     */
    public function refresh(string $clientId, string $clientSecret, string $refreshToken): array
    {
        $outcome = $this->token([
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'refresh_token' => $refreshToken,
            'grant_type'    => 'refresh_token',
        ]);

        return $outcome['ok'] === true ? ['ok' => true, 'tokens' => $outcome['tokens']] : ['ok' => false, 'code' => $outcome['code'], 'message' => $outcome['message']];
    }

    /**
     * One call to the token endpoint, read into tokens or a failure.
     *
     * @param array<string, string> $form
     * @return array{ok: true, tokens: array<string, mixed>, body: array<string, mixed>}|array{ok: false, code: string, message: string}
     */
    private function token(array $form): array
    {
        $response = $this->http->post(self::TOKEN_ENDPOINT, ['timeout' => 20, 'body' => $form]);

        if ($response->failed()) {
            return ['ok' => false, 'code' => OAuthErrorClassifier::NETWORK_FAILURE, 'message' => $response->error ?? 'The request failed.'];
        }

        $body = $response->json();
        if ($response->successful() && !empty($body['access_token']) && is_string($body['access_token'])) {
            $tokens = [
                'access_token'     => $body['access_token'],
                'refresh_token'    => is_string($body['refresh_token'] ?? null) ? $body['refresh_token'] : '',
                'token_expires_at' => isset($body['expires_in']) ? time() + (int) $body['expires_in'] : 0,
            ];

            return ['ok' => true, 'tokens' => $tokens, 'body' => $body];
        }

        $refused = OAuthExchangeException::fromTokenResponse($body);
        $message = $refused?->getMessage() ?? sprintf('Google answered with HTTP %d.', $response->status);
        $code    = is_string($body['error'] ?? null) && $body['error'] !== '' ? $body['error'] : ($response->status >= 500 ? 'server_error' : 'provider_error');

        return ['ok' => false, 'code' => $code, 'message' => $message];
    }
}
