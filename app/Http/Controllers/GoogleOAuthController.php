<?php
/**
 * The Google connect endpoints: start the sign-in, and receive it back.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Http\Controllers;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Http\JsonResponse;
use Illuminate\MazeSmtp\Http\Request;
use Illuminate\MazeSmtp\Http\Response;
use Illuminate\MazeSmtp\Routing\Controller;
use MazeSmtp\Models\Connection;
use MazeSmtp\OAuth\OAuthConnectionState;
use MazeSmtp\OAuth\OAuthLifecycle;
use MazeSmtp\OAuth\GoogleOAuth;
use MazeSmtp\OAuth\OAuthProviderRegistry;
use MazeSmtp\OAuth\OAuthRedirectUri;
use MazeSmtp\OAuth\OAuthReturnGuard;
use MazeSmtp\OAuth\OAuthState;
use MazeSmtp\Repositories\ConnectionRepository;

/**
 * `authorize` (admins) returns the Google consent address. `callback` is public: Google's redirect, relayed by
 * MazeSMTP's relay, carries no login cookie, so the signed state is its only proof. The route is registered without
 * the `auth` middleware in `routes/api.php`.
 *
 * @since 1.2.0
 */
class GoogleOAuthController extends Controller
{
    public function __construct(
        protected ConnectionRepository $connections,
        protected GoogleOAuth $oauth,
        protected OAuthConnectionState $state,
        protected OAuthReturnGuard $guard,
        protected OAuthLifecycle $lifecycle,
    ) {
        parent::__construct();
    }

    /**
     * `GET /oauth/google/authorize?connection_id=` returns `{authorization_url}`.
     */
    public function startAuthorize(Request $request): JsonResponse
    {
        $connection = $this->googleConnection((int) $request->query('connection_id', 0));
        if (!$connection instanceof Connection) {
            return $this->error(__('Verify the app details first, then authorize with Google.', 'maze-smtp'), 422);
        }

        $clientId = (string) $connection->setting('client_id', '');
        if ($clientId === '' || (string) $connection->setting('mode', '') !== 'api' || $this->state->clientSecret($connection) === null) {
            return $this->error(__('Verify the Client ID and Client Secret of the Gmail API connection first.', 'maze-smtp'), 422);
        }

        $state = OAuthState::encode($connection->id, OAuthProviderRegistry::GOOGLE);

        return $this->ok(['authorization_url' => $this->oauth->authorizeUrl($clientId, OAuthRedirectUri::google(), $state)]);
    }

    /**
     * `GET /oauth/google/callback?code=&state=` exchanges the code, saves the tokens and returns to the connection
     * screen with the outcome in the query string.
     */
    public function callback(Request $request): Response
    {
        $code  = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');
        $error = (string) $request->query('error', '');

        $decoded = $state === '' ? null : OAuthState::decode($state);
        $id      = $decoded['connection_id'] ?? 0;

        if ($error !== '') {
            // The provider's code is reduced to lower-case letters, digits, dashes and underscores before it is shown.
            $reason = sanitize_key(substr($error, 0, 64));

            if ($error === 'access_denied') {
                $message = __('Google access was not granted.', 'maze-smtp');
            } elseif ($reason === '') {
                $message = __('Google did not complete the authorization.', 'maze-smtp');
            } else {
                /* translators: %s: the short error code Google returned, such as "invalid_scope". */
                $message = sprintf(__('Google did not complete the authorization (%s).', 'maze-smtp'), $reason);
            }

            return $this->back($id, 'error', $message);
        }

        if ($code === '' || $decoded === null) {
            return $this->back($id, 'error', __('The Google response was incomplete or expired. Authorize again.', 'maze-smtp'));
        }

        if (!$this->guard->accepts($state, $id, OAuthProviderRegistry::GOOGLE)) {
            return $this->back($id, 'error', __('The authorization expired or was already used. Authorize again.', 'maze-smtp'));
        }

        $connection = $this->googleConnection($id);
        if (!$connection instanceof Connection) {
            return $this->back($id, 'error', __('That Google connection no longer exists.', 'maze-smtp'));
        }

        if ((string) $connection->setting('mode', '') !== 'api') {
            return $this->back($id, 'error', __('That connection no longer uses the Gmail API. Choose Gmail API, save it, then authorize again.', 'maze-smtp'));
        }

        // Marked used before the exchange, so a second request with the same state is refused even while the first one runs.
        if (!$this->guard->consume($state)) {
            return $this->back($id, 'error', __('The authorization could not be completed. Authorize again.', 'maze-smtp'));
        }

        $exchange = $this->oauth->exchangeCode(
            (string) $connection->setting('client_id', ''),
            (string) $this->state->clientSecret($connection),
            $code,
            OAuthRedirectUri::google(),
        );
        if ($exchange['ok'] === false) {
            return $this->back($id, 'error', $exchange['message']);
        }

        if (!OAuthLifecycle::keepsSignIn($exchange['tokens'])) {
            return $this->back($id, 'error', __('Google did not return a refresh token, so MazeSMTP cannot keep this sign-in. Remove MazeSMTP from your connected apps in your Google Account, then sign in again.', 'maze-smtp'));
        }

        try {
            $this->lifecycle->reconnected($connection, $exchange['tokens']);
        } catch (\Throwable) {
            return $this->back($id, 'error', __('Could not save the Google sign-in. Check the site\'s security keys, then authorize again.', 'maze-smtp'));
        }

        return $this->back($id, 'success', '');
    }

    /**
     * The connection if it exists and uses the Google mailer.
     */
    private function googleConnection(int $id): ?Connection
    {
        if ($id <= 0) {
            return null;
        }

        $connection = $this->connections->find($id);

        return $connection instanceof Connection && $connection->mailer === 'google' ? $connection : null;
    }

    /**
     * Redirect back to the connection screen. The outcome is in the query string; the screen shows it once.
     *
     * The screen opens on the connection the sign-in was for. That connection is often still unsaved from the owner's
     * point of view (verified, then authorized), so the owner reviews it there and saves it once, instead of being
     * sent to the list and back. A connection that no longer exists falls back to the list.
     */
    private function back(int $id, string $status, string $message): Response
    {
        $query = ['page' => 'maze-smtp', 'oauth' => OAuthProviderRegistry::GOOGLE, 'status' => $status];
        if ($message !== '') {
            $query['message'] = $message;
        }

        $exists = $this->googleConnection($id) !== null;
        if ($exists) {
            $query['connection'] = (string) $id;
        }

        $screen = $exists ? '#/connections/edit/' . $id : '#/connections';

        return $this->redirect(admin_url('admin.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986)) . $screen);
    }
}
