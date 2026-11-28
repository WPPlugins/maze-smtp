<?php
/**
 * REST controller for the Telegram alert settings.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Alerts;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Http\JsonResponse;
use Illuminate\MazeSmtp\Http\Request;
use Illuminate\MazeSmtp\Routing\Controller;
use MazeSmtp\Support\Secrets;

/**
 * The bot token is write-only: it is saved encrypted and only reported as present. Detect and Test use the token in
 * the form when one is typed, and the saved token otherwise.
 *
 * @since 1.2.0
 */
class TelegramAlertController extends Controller
{
    public function __construct(
        protected TelegramSettings $settings,
        protected TelegramBot $bot,
        protected Secrets $secrets,
    ) {
        parent::__construct();
    }

    /**
     * `GET /alerts/telegram`
     */
    public function show(): JsonResponse
    {
        return $this->ok($this->present());
    }

    /**
     * `PUT /alerts/telegram`: save the chat and the bot; a typed token replaces the saved one.
     */
    public function update(Request $request): JsonResponse
    {
        $record = $this->settings->load();
        $label  = trim(sanitize_text_field((string) $request->input('label', '')));
        $chatId = trim((string) $request->input('chat_id', ''));
        $thread = (int) $request->input('message_thread_id', 0);
        $token  = trim((string) $request->input('bot_token', ''));
        $enable = filter_var($request->input('enabled', false), FILTER_VALIDATE_BOOLEAN);

        $errors = [];
        if ($chatId !== '' && !preg_match('/^-?\d{1,20}$/', $chatId)) {
            $errors['chat_id'][] = __('The chat ID is a number, for example 123456789 or -1001234567890.', 'maze-smtp');
        }
        if ($thread < 0) {
            $errors['message_thread_id'][] = __('The topic ID is a positive number, or empty.', 'maze-smtp');
        }

        $encrypted = $record['bot_token'];
        if ($token !== '') {
            if (!preg_match(TelegramBot::TOKEN_PATTERN, $token)) {
                $errors['bot_token'][] = __('That does not look like a bot token. Copy the whole token from BotFather.', 'maze-smtp');
            } elseif (!$this->secrets->canEncrypt()) {
                $errors['bot_token'][] = __('Set a random MAZE_SMTP_SECRET_KEY (at least 32 characters) or unique WordPress keys and salts in wp-config.php before saving credentials.', 'maze-smtp');
            } else {
                $encrypted = $this->secrets->encrypt($token);
            }
        }

        if ($enable && ($chatId === '' || $encrypted === '')) {
            $errors['enabled'][] = __('Enter the bot token and the chat ID before turning alerts on.', 'maze-smtp');
        }

        if ($errors !== []) {
            return $this->validationError($errors);
        }

        $this->settings->save([
            'label'             => $label,
            'chat_id'           => $chatId,
            'message_thread_id' => $thread,
            'enabled'           => $enable,
            'bot_token'         => $encrypted,
        ]);

        return $this->ok($this->present());
    }

    /**
     * `POST /alerts/telegram/detect`: list the chats the bot has seen, so the owner can pick one.
     */
    public function detect(Request $request): JsonResponse
    {
        $token = $this->tokenFrom($request);
        if ($token === null) {
            return $this->validationError(['bot_token' => [__('Enter the bot token first.', 'maze-smtp')]]);
        }

        $found = $this->bot->chats($token);
        if (!$found['ok']) {
            return $this->error($found['message'], 422);
        }

        return $this->ok([
            'chats'   => $found['chats'],
            'message' => $found['chats'] === [] ? __('No chats found yet. Send any message to the bot in Telegram, then try again.', 'maze-smtp') : '',
        ]);
    }

    /**
     * `POST /alerts/telegram/test`: send one test message with the values in the form.
     */
    public function test(Request $request): JsonResponse
    {
        $token  = $this->tokenFrom($request);
        $chatId = trim((string) $request->input('chat_id', $this->settings->load()['chat_id']));
        $thread = (int) $request->input('message_thread_id', $this->settings->load()['message_thread_id']);

        if ($token === null || $chatId === '') {
            return $this->validationError(['chat_id' => [__('Enter the bot token and the chat ID first.', 'maze-smtp')]]);
        }

        $sent = $this->bot->send($token, $chatId, $thread, implode("\n", [
            'MazeSMTP test message.',
            '',
            'This chat receives an alert when a Google Workspace connection in MazeSMTP is paused.',
        ]));

        if (!$sent['ok']) {
            return $this->error($sent['message'], 422);
        }

        return $this->ok(['message' => __('The test message was sent.', 'maze-smtp')]);
    }

    /**
     * The token typed in the form, else the saved one; `null` when neither can be read.
     */
    private function tokenFrom(Request $request): ?string
    {
        $typed = trim((string) $request->input('bot_token', ''));
        if ($typed !== '') {
            return preg_match(TelegramBot::TOKEN_PATTERN, $typed) === 1 ? $typed : null;
        }

        return $this->settings->botToken();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(): array
    {
        $record = $this->settings->load();

        return [
            'label'             => $record['label'],
            'chat_id'           => $record['chat_id'],
            'message_thread_id' => $record['message_thread_id'],
            'enabled'           => $record['enabled'],
            'has_bot_token'     => $record['bot_token'] !== '',
            'ready'             => $this->settings->ready(),
        ];
    }
}
