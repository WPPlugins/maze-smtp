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
use MazeSmtp\Mail\DeliveryService;
use MazeSmtp\Models\Message;

/**
 * `POST /test-email` with `{to, connection_id?}`: sends a test through the real lifecycle and returns the logged
 * message with its attempts. With a connection id, that connection alone is tested (no fallback, no retry).
 *
 * @since 0.1.0
 */
class TestEmailController extends Controller
{
    public function send(Request $request, DeliveryService $delivery, MessageLog $log, Connections $connections): JsonResponse
    {
        $to = sanitize_email((string) $request->input('to', ''));
        if (!is_email($to)) {
            return $this->validationError(['to' => [__('Enter a valid email address.', 'maze-smtp')]]);
        }

        $connectionId = (int) $request->input('connection_id', 0);
        if ($connectionId > 0 && $connections->find($connectionId) === null) {
            return $this->validationError(['connection_id' => [__('That connection does not exist.', 'maze-smtp')]]);
        }

        $site    = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        /* translators: %s: site name. */
        $subject = sprintf(__('MazeSMTP test email from %s', 'maze-smtp'), $site);
        $body    = $this->body($site);

        $before = (int) (Message::query()->select('id')->orderBy('id', 'desc')->first()->id ?? 0);

        $delivery->forceNext($connectionId > 0 ? $connectionId : null, 'maze-smtp:test');
        try {
            $sent = wp_mail($to, $subject, $body, ['Content-Type: text/html; charset=UTF-8']);
        } finally {
            // Another plugin may have short-circuited wp_mail() before MazeSMTP saw it: never route a later email.
            $delivery->forceNext(null);
        }

        $message = $log->latestDetailAfter($before, 'maze-smtp:test');

        return $this->ok([
            'sent'    => (bool) $sent,
            'message' => $message instanceof Message ? MessageResource::detail($message) : null,
        ]);
    }

    protected function body(string $site): string
    {
        $time = wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'));

        return '<!doctype html><html><body style="font-family:-apple-system,Segoe UI,Roboto,sans-serif;color:#0f172a;line-height:1.5">'
            . '<h2 style="margin:0 0 12px">' . esc_html__('It works!', 'maze-smtp') . '</h2>'
            /* translators: %s: site name. */
            . '<p>' . esc_html(sprintf(__('This test email was sent by MazeSMTP on %s.', 'maze-smtp'), $site)) . '</p>'
            /* translators: %s: date and time. */
            . '<p style="color:#64748b;font-size:13px">' . esc_html(sprintf(__('Sent %s.', 'maze-smtp'), (string) $time)) . '</p>'
            . '</body></html>';
    }
}
