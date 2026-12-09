<?php
/**
 * Messages REST controller.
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
use MazeSmtp\Http\Resources\MessageResource;
use MazeSmtp\Logs\MessageLog;
use MazeSmtp\Models\Message;

/**
 * The email log: list, read, delete.
 *
 * @since 0.1.0
 */
class MessageController extends Controller
{
    public function __construct(protected MessageLog $log)
    {
        parent::__construct();
    }

    /**
     * `GET /messages?status=&search=&connection_id=&period=&before=&per_page=`: keyset paging; pass the
     * `meta.next` of one page as `before` to get the next.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->query('per_page', 25)));
        $result  = $this->log->page(
            $this->filters($request),
            max(0, (int) $request->query('before', 0)),
            $perPage,
            max(0, (int) $request->query('page', 0)),
        );

        return $this->ok([
            'items' => array_map([MessageResource::class, 'summary'], $result['items']),
            'meta'  => [
                'total'    => $result['total'],
                'per_page' => $perPage,
                'next'     => $result['next'],
            ],
        ]);
    }

    /**
     * `GET /messages/{id}`
     */
    public function show(Request $request): JsonResponse
    {
        $message = $this->log->findDetail((int) $request->route('id'));
        if (!$message instanceof Message) {
            return $this->notFound(__('That message is not in the log.', 'maze-smtp'));
        }

        return $this->ok(MessageResource::detail($message));
    }

    /**
     * `DELETE /messages/{id}`
     */
    public function destroy(Request $request): JsonResponse
    {
        $result = $this->log->delete([(int) $request->route('id')]);

        if ($result['deleted'] === 0) {
            return $this->error(__('The message is being sent right now, or is no longer in the log.', 'maze-smtp'), 409);
        }

        return $this->ok($result);
    }

    /**
     * `POST /messages/delete` with `{ids: [..]}` or `{all: true, status?, search?, connection_id?, period?}`.
     */
    public function bulkDelete(Request $request): JsonResponse
    {
        if ($request->input('all') === true || $request->input('all') === 'true') {
            $filters = $this->filters($request, 'input');
            $errors  = $this->filterErrors($request, $filters);
            if ($errors !== []) {
                // An unrecognised filter is dropped by the query, which would widen the delete to more rows: refuse it.
                return $this->validationError($errors);
            }

            return $this->ok($this->log->deleteMatching($filters));
        }

        $ids = $request->input('ids', []);
        if (!is_array($ids) || $ids === []) {
            return $this->validationError(['ids' => [__('Choose at least one message.', 'maze-smtp')]]);
        }

        return $this->ok($this->log->delete(array_values(array_map('intval', $ids))));
    }

    /**
     * The problems with the filters of a bulk delete: a value the log does not know is an error, not an absent filter.
     *
     * @param array{status: string, search: string, connection_id: int, period: string} $filters
     * @return array<string, list<string>>
     */
    protected function filterErrors(Request $request, array $filters): array
    {
        $errors = [];

        if ($filters['status'] !== '' && !in_array($filters['status'], [...Message::STATUSES, 'in_progress'], true)) {
            $errors['status'] = [__('Choose a status from the list.', 'maze-smtp')];
        }

        if ($filters['period'] !== '' && !isset(MessageLog::PERIODS[$filters['period']])) {
            $errors['period'] = [__('Choose a period from the list.', 'maze-smtp')];
        }

        $connection = $request->input('connection_id');
        $given      = $connection !== null && $connection !== '' && $connection !== 0 && $connection !== '0';
        if ($given && (!is_numeric($connection) || $filters['connection_id'] < 1)) {
            $errors['connection_id'] = [__('That connection does not exist.', 'maze-smtp')];
        }

        return $errors;
    }

    /**
     * @return array{status: string, search: string, connection_id: int, period: string}
     */
    protected function filters(Request $request, string $from = 'query'): array
    {
        return [
            'status'        => sanitize_key((string) $request->{$from}('status', '')),
            'search'        => sanitize_text_field((string) $request->{$from}('search', '')),
            'connection_id' => (int) $request->{$from}('connection_id', 0),
            'period'        => sanitize_key((string) $request->{$from}('period', '')),
        ];
    }
}
