<?php
/**
 * The Microsoft 365 connect endpoints: start the sign-in, receive it back, and check the app details.
 *
 * @package MazeSmtp
 * @since   1.3.0
 */

declare(strict_types=1);

namespace MazeSmtp\Http\Controllers;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Http\JsonResponse;
use Illuminate\MazeSmtp\Http\Request;
use Illuminate\MazeSmtp\Http\Response;
use Illuminate\MazeSmtp\Routing\Controller;
use MazeSmtp\Models\Connection;
use MazeSmtp\OAuth\MicrosoftOAuth;
use MazeSmtp\OAuth\MicrosoftTenant;
use MazeSmtp\OAuth\OAuthConnectionState;
use MazeSmtp\OAuth\OAuthLifecycle;
use MazeSmtp\OAuth\OAuthProviderRegistry;
use MazeSmtp\OAuth\OAuthRedirectUri;
use MazeSmtp\OAuth\OAuthReturnGuard;
use MazeSmtp\OAuth\OAuthState;
use MazeSmtp\Repositories\ConnectionRepository;

/**
 * `authorize` (admins) returns the Microsoft consent address. `check` (admins) runs the client-credentials check on the
 * saved app details. `callback` is public: Microsoft's redirect, relayed by MazeSMTP's relay, carries no login cookie,
 * so the signed state is its only proof. The route is registered without the `auth` middleware in `routes/api.php`.
 *
 * @since 1.3.0
 */
class MicrosoftOAuthController extends Controller
{
    public function __construct(
        protected ConnectionRepository $connections,
        protected MicrosoftOAuth $oauth,
        protected OAuthConnectionState $state,
        protected OAuthReturnGuard $guard,
        protected OAuthLifecycle $lifecycle,
    ) {
        parent::__construct();
    }

    /**
     * `GET /oauth/microsoft/authorize?connection_id=` returns `{authorization_url}`.
     */
    public function startAuthorize(Request $request): JsonResponse
    {
        $connection = $this->microsoftConnection((int) $request->query('connection_id', 0));
        if (!$connection instanceof Connection) {
            return $this->error(__('Check the app details first, then authorize with Microsoft.', 'maze-smtp'), 422);
        }

        $clientId = (string) $connection->setting('client_id', '');
        $tenant   = (string) $connection->setting('tenant_id', MicrosoftTenant::DEFAULT);
        if ($clientId === '' || $this->state->clientSecret($connection) === null) {
            return $this->error(__('Enter the Client ID and Client secret of the Microsoft 365 connection first.', 'maze-smtp'), 422);
        }

        if (!MicrosoftTenant::isValid($tenant)) {
            return $this->error(__('The Microsoft tenant is not valid. Enter a tenant ID, a domain, or common, organizations or consumers.', 'maze-smtp'), 422);
        }

        $state = OAuthState::encode($connection->id, OAuthProviderRegistry::MICROSOFT);

        return $this->ok(['authorization_url' => $this->oauth->authorizeUrl($tenant, $clientId, OAuthRedirectUri::microsoft(), $state)]);
    }

    /**
     * `POST /oauth/microsoft/check?connection_id=` runs the client-credentials check on the saved app details. It proves
     * the tenant, the Client ID and the secret; it does not prove mail permission.
     */
    public function check(Request $request): JsonResponse
    {
        $connection = $this->microsoftConnection((int) $request->query('connection_id', 0));
        if (!$connection instanceof Connection) {
            return $this->error(__('Save the app details first, then check them.', 'maze-smtp'), 422);
        }

        $clientSecret = $this->state->clientSecret($connection);
        $result       = $this->oauth->checkCredentials(
            (string) $connection->setting('tenant_id', MicrosoftTenant::DEFAULT),
            (string) $connection->setting('client_id', ''),
            (string) $clientSecret,
        );

        return $result['ok']
            ? $this->ok(['ok' => true, 'message' => $result['message']])
            : $this->error($result['message'], 422);
    }

    /**
     * `GET /oauth/microsoft/callback?code=&state=` exchanges the code, saves the tokens and returns to the connection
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
                $message = __('Microsoft access was not granted.', 'maze-smtp');
            } elseif ($reason === '') {
                $message = __('Microsoft did not complete the authorization.', 'maze-smtp');
            } else {
                /* translators: %s: the short error code Microsoft returned, such as "invalid_scope". */
                $message = sprintf(__('Microsoft did not complete the authorization (%s).', 'maze-smtp'), $reason);
            }

            return $this->back($id, 'error', $message);
        }

        if ($code === '' || $decoded === null) {
            return $this->back($id, 'error', __('The Microsoft response was incomplete or expired. Authorize again.', 'maze-smtp'));
        }

        if (!$this->guard->accepts($state, $id, OAuthProviderRegistry::MICROSOFT)) {
            return $this->back($id, 'error', __('The authorization expired or was already used. Authorize again.', 'maze-smtp'));
        }

        $connection = $this->microsoftConnection($id);
        if (!$connection instanceof Connection) {
            return $this->back($id, 'error', __('That Microsoft connection no longer exists.', 'maze-smtp'));
        }

        if ((string) $connection->setting('mode', '') !== 'api') {
            return $this->back($id, 'error', __('That connection is not a Microsoft 365 connection. Save it, then authorize again.', 'maze-smtp'));
        }

        // Marked used before the exchange, so a second request with the same state is refused even while the first one runs.
        if (!$this->guard->consume($state)) {
            return $this->back($id, 'error', __('The authorization could not be completed. Authorize again.', 'maze-smtp'));
        }

        $exchange = $this->oauth->exchangeCode(
            (string) $connection->setting('tenant_id', MicrosoftTenant::DEFAULT),
            (string) $connection->setting('client_id', ''),
            (string) $this->state->clientSecret($connection),
            $code,
            OAuthRedirectUri::microsoft(),
        );
        if ($exchange['ok'] === false) {
            return $this->back($id, 'error', $exchange['message']);
        }

        if (!OAuthLifecycle::keepsSignIn($exchange['tokens'])) {
            return $this->back($id, 'error', __('Microsoft did not return a refresh token, so MazeSMTP cannot keep this sign-in. Remove MazeSMTP\'s access in your Microsoft account, then sign in again.', 'maze-smtp'));
        }

        try {
            $this->lifecycle->reconnected($connection, $exchange['tokens']);
        } catch (\Throwable) {
            return $this->back($id, 'error', __('Could not save the Microsoft sign-in. Check the site\'s security keys, then authorize again.', 'maze-smtp'));
        }

        return $this->back($id, 'success', '');
    }

    /**
     * The connection if it exists and uses the Microsoft mailer.
     */
    private function microsoftConnection(int $id): ?Connection
    {
        if ($id <= 0) {
            return null;
        }

        $connection = $this->connections->find($id);

        return $connection instanceof Connection && $connection->mailer === 'microsoft' ? $connection : null;
    }

    /**
     * Redirect back to the connection screen, with the outcome in the query string. The screen shows it once.
     */
    private function back(int $id, string $status, string $message): Response
    {
        $query = ['page' => 'maze-smtp', 'oauth' => OAuthProviderRegistry::MICROSOFT, 'status' => $status];
        if ($message !== '') {
            $query['message'] = $message;
        }

        $exists = $this->microsoftConnection($id) !== null;
        if ($exists) {
            $query['connection'] = (string) $id;
        }

        $screen = $exists ? '#/connections/edit/' . $id : '#/connections';

        return $this->redirect(admin_url('admin.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986)) . $screen);
    }
}
