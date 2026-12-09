<?php
/**
 * Test email REST controller.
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
use MazeSmtp\Mail\Connections;
use MazeSmtp\Mail\Templates\TestEmailFacts;
use MazeSmtp\Mail\Templates\TestEmailSender;
use MazeSmtp\Models\Message;

/**
 * `POST /test-email` with `{to, connection_id?}`: sends a test through the real lifecycle and returns the logged
 * message with its attempts. With a connection id, that connection alone is tested (no fallback, no retry).
 *
 * @since 0.1.0
 */
class TestEmailController extends Controller
{
    public function send(Request $request, TestEmailSender $sender, MessageLog $log, Connections $connections): JsonResponse
    {
        $to = sanitize_email((string) $request->input('to', ''));
        if (!is_email($to)) {
            return $this->validationError(['to' => [__('Enter a valid email address.', 'maze-smtp')]]);
        }

        $connectionId = (int) $request->input('connection_id', 0);
        if ($connectionId > 0 && $connections->find($connectionId) === null) {
            return $this->validationError(['connection_id' => [__('That connection does not exist.', 'maze-smtp')]]);
        }

        $sent = $sender->send($to, $connectionId, TestEmailFacts::TRIGGER_ADMIN);

        // The message this request captured, not the newest test row: overlapping tests cannot report each other's result.
        $captured = $sender->lastMessageId();
        $message  = $captured !== null ? $log->findDetail($captured) : null;

        return $this->ok([
            'sent'    => $sent,
            'message' => $message instanceof Message ? MessageResource::detail($message) : null,
        ]);
    }
}
