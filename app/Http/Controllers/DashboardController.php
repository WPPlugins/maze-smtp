<?php
/**
 * Dashboard REST controller.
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
use MazeSmtp\Logs\DashboardStats;
use MazeSmtp\Mail\Connections;
use MazeSmtp\Models\Message;
use MazeSmtp\Support\ReviewPrompt;
use MazeSmtp\Support\Settings;

/**
 * `GET /dashboard`: delivery figures for a window of days and the sending setup at a glance. `POST dashboard/review/dismiss`
 * records that this admin account closed the review request.
 *
 * @since 0.1.0
 */
class DashboardController extends Controller
{
    public function index(Request $request, DashboardStats $stats, Connections $connections, Settings $settings, ReviewPrompt $review): JsonResponse
    {
        $summary = $stats->summary((int) $request->query('days', 7));

        $nextRetry = Message::query()->select('id', 'next_attempt_at')
            ->where('status', Message::RETRY_SCHEDULED)
            ->orderBy('next_attempt_at')
            ->first();

        $default  = $connections->primary();
        $fallback = $connections->find($settings->int('fallback_connection_id'));

        return $this->ok($summary + [
            'setup'    => [
                'simulate'          => $settings->bool('simulate'),
                'retry_enabled'     => $settings->bool('retry_enabled'),
                'connections'       => count($connections->all()),
                'available'         => count($connections->available()),
                'default'           => ['id' => $default->id, 'name' => $default->name, 'mailer' => $default->mailer, 'from_email' => $default->from_email],
                'fallback'          => $fallback ? ['id' => $fallback->id, 'name' => $fallback->name, 'mailer' => $fallback->mailer, 'available' => $connections->isAvailable($fallback)] : null,
                'retries_waiting'   => Message::query()->where('status', Message::RETRY_SCHEDULED)->count(),
                'next_retry_at'     => $nextRetry ? MessageResource::time($nextRetry->next_attempt_at) : null,
            ],
            'review'   => ['dismissed' => $review->dismissedBy($this->userId())],
        ]);
    }

    /** `POST dashboard/review/dismiss`: the review request stays closed for this admin account. */
    public function dismissReview(ReviewPrompt $review): JsonResponse
    {
        $userId = $this->userId();
        if ($userId === 0) {
            return $this->unauthorized();
        }

        if (!$review->dismiss($userId)) {
            return $this->error(__('The review request could not be closed. Try again.', 'maze-smtp'), 500);
        }

        return $this->ok(['dismissed' => true]);
    }
}
