<?php
/**
 * The Telegram alert's settings: the bot, the chat and whether alerts are live.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Alerts;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\WordPress\Settings\SettingsRepository;
use MazeSmtp\Support\Secrets;

/**
 * One record in the plugin's settings store. The bot token is encrypted with {@see Secrets} and never returned by the
 * REST API; the record holds no other secret.
 *
 * @since 1.2.0
 */
final class TelegramSettings
{
    /** The settings-store key of the record. */
    public const KEY = 'telegram_alert';

    public function __construct(
        protected SettingsRepository $store,
        protected Secrets $secrets,
    ) {
    }

    /**
     * The saved record with defaults for every field.
     *
     * @since 1.2.0
     * @return array{label: string, chat_id: string, message_thread_id: int, enabled: bool, bot_token: string}
     */
    public function load(): array
    {
        $record = $this->store->get(self::KEY, []);
        $record = is_array($record) ? $record : [];

        return [
            'label'             => (string) ($record['label'] ?? ''),
            'chat_id'           => (string) ($record['chat_id'] ?? ''),
            'message_thread_id' => (int) ($record['message_thread_id'] ?? 0),
            'enabled'           => (bool) ($record['enabled'] ?? false),
            'bot_token'         => (string) ($record['bot_token'] ?? ''),
        ];
    }

    /**
     * Save the record. The bot token is already encrypted by the caller.
     *
     * @since 1.2.0
     * @param array{label: string, chat_id: string, message_thread_id: int, enabled: bool, bot_token: string} $record
     */
    public function save(array $record): void
    {
        if (!$this->store->setEntity(self::KEY, $record)) {
            throw new \RuntimeException('Could not save the Telegram alert settings.');
        }
    }

    /**
     * The bot token in plain text, or `null` when none is stored or it can no longer be read.
     *
     * @since 1.2.0
     */
    public function botToken(): ?string
    {
        $token = $this->secrets->decrypt($this->load()['bot_token']);

        return $token === null || $token === '' ? null : $token;
    }

    /**
     * Alerts are live, and there is a chat and a readable token to send them with.
     *
     * @since 1.2.0
     */
    public function ready(): bool
    {
        $record = $this->load();

        return $record['enabled'] && $record['chat_id'] !== '' && $this->botToken() !== null;
    }
}
