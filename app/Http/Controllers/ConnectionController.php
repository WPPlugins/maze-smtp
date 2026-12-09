<?php
/**
 * Connections REST controller.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Http\Controllers;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Http\JsonResponse;
use Illuminate\MazeSmtp\Http\Request;
use Illuminate\MazeSmtp\Routing\Controller;
use MazeSmtp\Http\Resources\ConnectionResource;
use MazeSmtp\Mail\Connections;
use MazeSmtp\Mail\Transports\ConnectionCheck;
use MazeSmtp\Mail\Transports\TransportRegistry;
use MazeSmtp\Models\Connection;
use MazeSmtp\Repositories\ConnectionRepository;
use MazeSmtp\Support\Settings;

/**
 * Create, edit and remove connections. Each connection has exactly one sender, and no two connections share one.
 *
 * @since 0.1.0
 */
class ConnectionController extends Controller
{
    public function __construct(
        protected Connections $connections,
        protected TransportRegistry $transports,
        protected Settings $settings,
        protected ConnectionRepository $repository,
    ) {
        parent::__construct();
    }

    /**
     * `GET /connections`
     */
    public function index(): JsonResponse
    {
        return $this->ok([
            'items'   => array_map(fn (Connection $c): array => ConnectionResource::present($c, $this->connections, $this->transports, $this->settings), $this->connections->all()),
            'mailers' => $this->transports->mailers(),
        ]);
    }

    /**
     * `POST /connections/{id}/check`: asks the provider how the saved connection's account is set up. It sends no mail.
     * Only a transport that implements {@see ConnectionCheck} has one.
     */
    public function check(Request $request): JsonResponse
    {
        $connection = $this->repository->find((int) $request->route('id'));
        if (!$connection instanceof Connection) {
            return $this->notFound(__('That connection does not exist.', 'maze-smtp'));
        }

        $transport = $this->transports->get($connection->mailer);
        if (!$transport instanceof ConnectionCheck) {
            return $this->error(__('This connection type has no connection check.', 'maze-smtp'), 422);
        }

        $result = $transport->check($connection);

        return $result['ok']
            ? $this->ok(['ok' => true, 'message' => $result['message']])
            : $this->error($result['message'], 422);
    }

    /**
     * `POST /connections`
     */
    public function store(Request $request): JsonResponse
    {
        [$data, $errors] = $this->input($request, null);
        if ($errors !== []) {
            return $this->validationError($errors);
        }

        try {
            $connection = $this->repository->create($data);
        } catch (\DomainException) {
            return $this->validationError([
                'from_email' => [__('A connection already sends as this address.', 'maze-smtp')],
            ]);
        }
        $this->changed();

        // The first connection becomes the default.
        if ($this->settings->int('default_connection_id') === 0) {
            $refused = $this->settings->update(['default_connection_id' => $connection->id]);
            if ($refused !== []) {
                return $this->error(__('The connection was saved, but MazeSMTP could not make it the default. Reload before retrying.', 'maze-smtp'), 500);
            }
        }

        return $this->created(ConnectionResource::present($connection, $this->connections, $this->transports, $this->settings));
    }

    /**
     * `PUT /connections/{id}`
     */
    public function update(Request $request): JsonResponse
    {
        $connection = $this->repository->find((int) $request->route('id'));
        if (!$connection instanceof Connection) {
            return $this->notFound(__('That connection does not exist.', 'maze-smtp'));
        }

        [$data, $errors] = $this->input($request, $connection);
        if ($errors !== []) {
            return $this->validationError($errors);
        }

        try {
            $connection = $this->repository->update($connection->id, $data);
        } catch (\DomainException) {
            return $this->validationError([
                'from_email' => [__('A connection already sends as this address.', 'maze-smtp')],
            ]);
        }
        if (!$connection instanceof Connection) {
            return $this->notFound(__('That connection does not exist.', 'maze-smtp'));
        }
        $this->changed();

        return $this->ok(ConnectionResource::present($connection, $this->connections, $this->transports, $this->settings));
    }

    /**
     * `DELETE /connections/{id}`: also clears it as the default or fallback.
     */
    public function destroy(Request $request): JsonResponse
    {
        $connection = $this->repository->find((int) $request->route('id'));
        if (!$connection instanceof Connection) {
            return $this->notFound(__('That connection does not exist.', 'maze-smtp'));
        }

        $id = $connection->id;
        $roleUpdates = [];
        foreach (['default_connection_id', 'fallback_connection_id'] as $role) {
            if ($this->settings->int($role) === $id) {
                $roleUpdates[$role] = 0;
            }
        }
        if ($roleUpdates !== [] && $this->settings->update($roleUpdates) !== []) {
            return $this->error(__('The connection roles could not all be updated, so the connection was not deleted. Reload and check its roles before retrying.', 'maze-smtp'), 500);
        }

        if (!$this->repository->delete($id)) {
            return $this->error(__('The connection could not be deleted. Check the database, then try again.', 'maze-smtp'), 500);
        }
        $this->changed();

        return $this->ok(['deleted' => $id]);
    }

    /**
     * The cleaned fields and every validation error. The mailer's own settings are checked by its transport; a
     * secret left empty keeps the stored one.
     *
     * @return array{0: array<string, mixed>, 1: array<string, list<string>>}
     */
    protected function input(Request $request, ?Connection $existing): array
    {
        $requestedMailer = sanitize_key((string) $request->input('mailer', $existing->mailer ?? 'php'));
        $data = [
            'name'       => sanitize_text_field((string) $request->input('name', '')),
            'mailer'     => $existing->mailer ?? $requestedMailer,
            'from_email' => sanitize_email((string) $request->input('from_email', '')),
            'from_name'  => sanitize_text_field((string) $request->input('from_name', '')),
            'settings'   => [],
            'enabled'    => filter_var($request->input('enabled', true), FILTER_VALIDATE_BOOLEAN),
            // Sender rules (see Mail\SenderIdentity); a field left out keeps its default.
            'force_from_email' => filter_var($request->input('force_from_email', $existing->force_from_email ?? true), FILTER_VALIDATE_BOOLEAN),
            'force_from_name'  => filter_var($request->input('force_from_name', $existing->force_from_name ?? false), FILTER_VALIDATE_BOOLEAN),
            'return_path'      => filter_var($request->input('return_path', $existing->return_path ?? true), FILTER_VALIDATE_BOOLEAN),
        ];

        $errors    = $this->errorsFor($data, $existing?->id);
        if ($existing !== null && $requestedMailer !== $existing->mailer) {
            $errors['mailer'][] = __('A connection keeps the mailer it was created with. Create another connection to use a different mailer.', 'maze-smtp');
        }
        $transport = $this->transports->get($data['mailer']);

        if ($transport !== null) {
            $input   = $request->input('settings', []);
            $current = $existing !== null && $existing->mailer === $data['mailer'] ? $existing->settings : [];
            $result  = $transport->normalize(is_array($input) ? $input : [], $current);

            $data['settings'] = $result['settings'];
            $errors           = array_merge($errors, $result['errors']);
        }

        return [$data, $errors];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, list<string>>
     */
    protected function errorsFor(array $data, ?int $ignoreId): array
    {
        $errors = [];

        if ($data['name'] === '') {
            $errors['name'][] = __('Give the connection a name.', 'maze-smtp');
        }

        if (!in_array($data['mailer'], $this->transports->mailers(), true)) {
            $errors['mailer'][] = __('Choose a supported mailer.', 'maze-smtp');
        }

        if (!is_email($data['from_email'])) {
            $errors['from_email'][] = __('Enter the sender email address for this connection.', 'maze-smtp');
        } else {
            foreach ($this->connections->all() as $other) {
                if ($other->id !== $ignoreId && strcasecmp($other->from_email, $data['from_email']) === 0) {
                    /* translators: %s: connection name. */
                    $errors['from_email'][] = sprintf(__('The connection "%s" already sends as this address. Each sender can belong to one connection only.', 'maze-smtp'), $other->name);
                    break;
                }
            }
        }

        return $errors;
    }

    protected function changed(): void
    {
        $this->connections->flush();
    }
}
