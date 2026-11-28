<?php
/**
 * The Telegram Bot API calls MazeSMTP makes: send one message, and find chats the bot has seen.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Alerts;

defined('ABSPATH') || exit;

use MazeSmtp\Support\Http\HttpClient;

/**
 * Messages are plain text, so no markup in an error or a connection name can break the message. The bot token is
 * part of every request URL; it is removed from any error text before the text is returned.
 *
 * @since 1.2.0
 */
final class TelegramBot
{
    public const API = 'https://api.telegram.org';

    /** Telegram bot tokens look like `123456789:AAH...`. */
    public const TOKEN_PATTERN = '/^\d+:[A-Za-z0-9_-]{20,}$/';

    public function __construct(protected HttpClient $http)
    {
    }

    /**
     * Send one plain-text message.
     *
     * @since 1.2.0
     * @return array{ok: bool, message: string}
     */
    public function send(string $token, string $chatId, int $threadId, string $text): array
    {
        $body = ['chat_id' => $chatId, 'text' => $text];
        if ($threadId > 0) {
            $body['message_thread_id'] = $threadId;
        }

        $response = $this->http->post(self::API . '/bot' . $token . '/sendMessage', [
            'timeout' => 15,
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => (string) json_encode($body),
        ]);

        if ($response->failed()) {
            return ['ok' => false, 'message' => 'Could not reach Telegram: ' . $this->scrub((string) $response->error, $token)];
        }

        $reply = $response->json();
        if ($response->successful() && ($reply['ok'] ?? false) === true) {
            return ['ok' => true, 'message' => 'Sent.'];
        }

        $message = is_string($reply['description'] ?? null) && $reply['description'] !== '' ? $reply['description'] : sprintf('HTTP %d', $response->status);
        $retry   = (int) ($reply['parameters']['retry_after'] ?? 0);
        if ($retry > 0) {
            $message .= sprintf(' Retry in %d seconds.', $retry);
        }

        return ['ok' => false, 'message' => $this->scrub($message, $token)];
    }

    /**
     * The chats the bot has received messages from, with a readable label each. Telegram keeps the last day of
     * updates, so a chat appears only after someone wrote to the bot.
     *
     * @since 1.2.0
     * @return array{ok: bool, chats: list<array{id: string, label: string, type: string}>, message: string}
     */
    public function chats(string $token): array
    {
        $response = $this->http->get(self::API . '/bot' . $token . '/getUpdates?limit=100', ['timeout' => 15]);

        if ($response->failed()) {
            return ['ok' => false, 'chats' => [], 'message' => 'Could not reach Telegram: ' . $this->scrub((string) $response->error, $token)];
        }

        $reply = $response->json();
        if (!$response->successful() || ($reply['ok'] ?? false) !== true) {
            $message = is_string($reply['description'] ?? null) ? $reply['description'] : sprintf('HTTP %d', $response->status);

            return ['ok' => false, 'chats' => [], 'message' => $this->scrub($message, $token)];
        }

        $chats = [];
        foreach (is_array($reply['result'] ?? null) ? $reply['result'] : [] as $update) {
            if (!is_array($update)) {
                continue;
            }
            foreach (['message', 'edited_message', 'channel_post', 'my_chat_member'] as $kind) {
                $chat = $update[$kind]['chat'] ?? null;
                if (is_array($chat) && isset($chat['id'])) {
                    $chats[(string) $chat['id']] = ['id' => (string) $chat['id'], 'label' => $this->label($chat), 'type' => (string) ($chat['type'] ?? '')];
                }
            }
        }

        return ['ok' => true, 'chats' => array_values($chats), 'message' => ''];
    }

    /**
     * @param array<string, mixed> $chat
     */
    private function label(array $chat): string
    {
        if (is_string($chat['title'] ?? null) && $chat['title'] !== '') {
            return $chat['title'];
        }

        $name = trim((string) ($chat['first_name'] ?? '') . ' ' . (string) ($chat['last_name'] ?? ''));
        if ($name !== '') {
            return isset($chat['username']) ? sprintf('%s (@%s)', $name, $chat['username']) : $name;
        }

        return isset($chat['username']) ? '@' . $chat['username'] : (string) ($chat['id'] ?? '');
    }

    /**
     * Removes the bot token from text that may contain the request URL.
     */
    private function scrub(string $text, string $token): string
    {
        return $token === '' ? $text : str_replace($token, '[bot token]', $text);
    }
}
