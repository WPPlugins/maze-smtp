<?php
/**
 * The one alert MazeSMTP Free sends: a Google connection that was paused.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Alerts;

defined('ABSPATH') || exit;

use MazeSmtp\Models\Connection;

/**
 * Sent once per pause, by the code that paused the connection. Nothing else in MazeSMTP sends an alert: no email
 * failure alerts, no connection health alerts, and no channel cap or upgrade note (ADR 009).
 *
 * @since 1.2.0
 */
final class TelegramSignInAlert implements SignInAlert
{
    public function __construct(
        protected TelegramSettings $settings,
        protected TelegramBot $bot,
    ) {
    }

    /**
     * Send the paused-connection message. Returns `false` when alerts are off or incomplete, or the message did not
     * reach the chat. A failed alert never stops the refresh that triggered it.
     *
     * @since 1.2.0
     */
    public function signInLost(Connection $connection, string $reason): bool
    {
        if (!$this->settings->ready()) {
            return false;
        }

        $record = $this->settings->load();
        $token  = $this->settings->botToken();
        if ($token === null) {
            return false;
        }

        $text = implode("\n", [
            'MazeSMTP: a Google connection is paused.',
            '',
            'Connection: ' . $connection->name,
            'Sender: ' . $connection->from_email,
            'Reason: ' . $reason,
            '',
            'Mail from this connection is skipped until you reconnect it with Google in MazeSMTP. Mail uses another connection when one is available.',
        ]);

        return $this->bot->send($token, $record['chat_id'], $record['message_thread_id'], $text)['ok'];
    }
}
