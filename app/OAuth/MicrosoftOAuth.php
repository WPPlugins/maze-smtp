<?php
/**
 * Talks to the Microsoft identity platform: consent, token exchange, token refresh and the credential check.
 *
 * @package MazeSmtp
 * @since   1.3.0
 */

declare(strict_types=1);

namespace MazeSmtp\OAuth;

defined('ABSPATH') || exit;

use MazeSmtp\Support\Http\HttpClient;

/**
 * The scopes are BooleanSMTP's delegated set: `Mail.Send` to send as the signed-in user, `Mail.Send.Shared` to send
 * from a shared mailbox the user may use, `User.Read` to show which account signed in, and `offline_access` for a
 * refresh token. Nothing else is requested.
 *
 * Results are arrays, as {@see GoogleOAuth} returns them: `['ok' => true, 'tokens' => [...]]` or
 * `['ok' => false, 'code' => ..., 'message' => ...]`.
 *
 * @since 1.3.0
 */
final class MicrosoftOAuth
{
    public const SCOPES = 'offline_access https://graph.microsoft.com/Mail.Send https://graph.microsoft.com/Mail.Send.Shared https://graph.microsoft.com/User.Read';

    /** The scope of the client-credentials check, which asks for no mail permission. */
    public const CREDENTIAL_SCOPE = 'https://graph.microsoft.com/.default';

    /** Entra error codes that mean the app ID, the secret or the tenant is wrong. */
    private const REJECTED_CODES = ['AADSTS7000215', 'AADSTS700016', 'AADSTS7000222', 'AADSTS90002'];

    public function __construct(protected HttpClient $http)
    {
    }

    /**
     * The address the owner's browser opens to grant access. `select_account` lets the owner pick the mailbox owner.
     *
     * @since 1.3.0
     * @throws \InvalidArgumentException When the tenant is not valid (see {@see MicrosoftTenant::isValid()}).
     */
    public function authorizeUrl(string $tenant, string $clientId, string $redirectUri, string $state): string
    {
        $query = [
            'client_id'     => $clientId,
            'response_type' => 'code',
            'redirect_uri'  => $redirectUri,
            'response_mode' => 'query',
            'scope'         => self::SCOPES,
            'state'         => $state,
            'prompt'        => 'select_account',
        ];

        return MicrosoftTenant::endpoint($tenant, 'authorize') . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchange an authorization code for tokens, and read the signed-in address from Graph.
     *
     * @since 1.3.0
     * @return array{ok: true, tokens: array<string, mixed>}|array{ok: false, code: string, message: string}
     */
    public function exchangeCode(string $tenant, string $clientId, string $clientSecret, string $code, string $redirectUri): array
    {
        $outcome = $this->token($tenant, [
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'code'          => $code,
            'redirect_uri'  => $redirectUri,
            'grant_type'    => 'authorization_code',
            'scope'         => self::SCOPES,
        ]);

        if ($outcome['ok'] === false) {
            return ['ok' => false, 'code' => $outcome['code'], 'message' => $outcome['message']];
        }

        $account = OAuthAccountIdentity::fromMicrosoftGraph((string) $outcome['tokens']['access_token'], $this->http);
        if ($account !== '') {
            $outcome['tokens']['oauth_account_email'] = $account;
        }

        return ['ok' => true, 'tokens' => $outcome['tokens']];
    }

    /**
     * Get a new access token from a refresh token. Microsoft may issue a new refresh token; when it does not, the
     * caller keeps the stored one.
     *
     * @since 1.3.0
     * @return array{ok: true, tokens: array<string, mixed>}|array{ok: false, code: string, message: string}
     */
    public function refresh(string $tenant, string $clientId, string $clientSecret, string $refreshToken): array
    {
        $outcome = $this->token($tenant, [
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'refresh_token' => $refreshToken,
            'grant_type'    => 'refresh_token',
            'scope'         => self::SCOPES,
        ]);

        return $outcome['ok'] === true
            ? ['ok' => true, 'tokens' => $outcome['tokens']]
            : ['ok' => false, 'code' => $outcome['code'], 'message' => $outcome['message']];
    }

    /**
     * The client-credentials check from BooleanSMTP's preflight. It confirms that the tenant, the app ID and the secret
     * are accepted. It does not prove mail permission, and the screen says so.
     *
     * @since 1.3.0
     * @return array{ok: bool, message: string}
     */
    public function checkCredentials(string $tenant, string $clientId, string $clientSecret): array
    {
        try {
            $url = MicrosoftTenant::endpoint($tenant, 'token');
        } catch (\InvalidArgumentException) {
            return ['ok' => false, 'message' => __('The tenant must be common, organizations, consumers, a tenant ID or a domain.', 'maze-smtp')];
        }

        $response = $this->http->post($url, [
            'timeout' => 20,
            'body'    => [
                'client_id'     => $clientId,
                'client_secret' => $clientSecret,
                'grant_type'    => 'client_credentials',
                'scope'         => self::CREDENTIAL_SCOPE,
            ],
        ]);

        if ($response->failed()) {
            return ['ok' => false, 'message' => __('Could not reach the Microsoft sign-in service. Try again.', 'maze-smtp')];
        }

        $body = $response->json();
        if ($response->successful() && !empty($body['access_token'])) {
            return ['ok' => true, 'message' => __('Microsoft accepted the app details. This does not check mail permission: send a test email to confirm sending.', 'maze-smtp')];
        }

        $error = is_string($body['error'] ?? null) ? strtolower($body['error']) : '';
        $desc  = is_string($body['error_description'] ?? null) ? $body['error_description'] : '';
        foreach (self::REJECTED_CODES as $code) {
            if (str_contains($desc, $code)) {
                /* translators: %s: the error text Microsoft returned for the app details. */
                return ['ok' => false, 'message' => sprintf(__('Microsoft rejected the app details: %s', 'maze-smtp'), mb_substr($desc, 0, 300))];
            }
        }
        if ($error === 'invalid_client') {
            return ['ok' => false, 'message' => __('Microsoft rejected the Client ID or Client Secret.', 'maze-smtp')];
        }

        // Anything else is inconclusive: the app may still be fine, but its permission for the check is not set up.
        return ['ok' => true, 'message' => __('Microsoft did not confirm the details. Send a test email to check the connection.', 'maze-smtp')];
    }

    /**
     * One call to the token endpoint of the tenant, read into tokens or a failure.
     *
     * @param array<string, string> $form
     * @return array{ok: true, tokens: array<string, mixed>}|array{ok: false, code: string, message: string}
     */
    private function token(string $tenant, array $form): array
    {
        try {
            $url = MicrosoftTenant::endpoint($tenant, 'token');
        } catch (\InvalidArgumentException) {
            return ['ok' => false, 'code' => 'invalid_tenant', 'message' => __('The Microsoft tenant is not valid.', 'maze-smtp')];
        }

        $response = $this->http->post($url, ['timeout' => 20, 'body' => $form]);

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

            return ['ok' => true, 'tokens' => $tokens];
        }

        $refused = OAuthExchangeException::fromTokenResponse($body);
        $message = $refused?->getMessage() ?? sprintf('Microsoft answered with HTTP %d.', $response->status);
        $code    = is_string($body['error'] ?? null) && $body['error'] !== '' ? $body['error'] : ($response->status >= 500 ? 'server_error' : 'provider_error');

        return ['ok' => false, 'code' => $code, 'message' => $message];
    }
}
