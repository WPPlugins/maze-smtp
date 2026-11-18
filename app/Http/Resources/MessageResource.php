<?php
/**
 * Message JSON shapes.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Http\Resources;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\DeliveryService;
use MazeSmtp\Mail\Redactor;
use MazeSmtp\Models\Message;

/**
 * Turns messages and attempts into the shapes the REST API returns. Times are ISO 8601 in UTC.
 *
 * @since 0.1.0
 */
class MessageResource
{
    /** @var array<string, string>|null */
    protected static ?array $pluginNames = null;

    /**
     * The row shown in lists.
     *
     * @since 0.1.0
     * @return array<string, mixed>
     */
    public static function summary(Message $message): array
    {
        return [
            'id'              => $message->id,
            'status'          => $message->status,
            'subject'         => (string) $message->subject,
            'to'              => (string) $message->to_list,
            'from_email'      => (string) $message->from_email,
            'connection_id'   => $message->connection_id,
            'source'          => self::source((string) $message->source),
            'attempts'        => $message->attempt_count,
            'retries'         => $message->retry_count,
            'error_class'     => $message->error_class,
            'error'           => $message->last_error,
            'next_attempt_at' => self::time($message->next_attempt_at),
            'created_at'      => self::time($message->created_at),
            'sent_at'         => self::time($message->sent_at),
        ];
    }

    /**
     * The summary exposed to AI ability consumers, with recipient addresses masked throughout the payload.
     *
     * @since 1.0.0
     * @return array<string, mixed>
     */
    public static function abilitySummary(Message $message): array
    {
        $summary = self::summary($message);
        unset($summary['error']);

        $summary = self::maskAbilityValue($summary);
        foreach (['subject' => 2000, 'to' => 2000, 'from_email' => 254] as $field => $limit) {
            if (is_string($summary[$field]) && mb_strlen($summary[$field]) > $limit) {
                $summary[$field] = mb_substr($summary[$field], 0, $limit);
            }
        }

        $sourceLimits = ['type' => 32, 'slug' => 191, 'name' => 255];
        foreach ($sourceLimits as $field => $limit) {
            if (is_string($summary['source'][$field]) && mb_strlen($summary['source'][$field]) > $limit) {
                $summary['source'][$field] = mb_substr($summary['source'][$field], 0, $limit);
            }
        }

        return $summary;
    }

    /**
     * Everything about one message: envelope, full headers, body and every attempt.
     *
     * @since 0.1.0
     * @return array<string, mixed>
     */
    public static function detail(Message $message): array
    {
        $attemptLog = [];
        foreach (array_values(is_array($message->attempt_log) ? $message->attempt_log : []) as $index => $attempt) {
            if (is_array($attempt)) {
                $attemptLog[] = self::attempt($attempt, $index);
            }
        }

        return self::summary($message) + [
            'from_name'           => (string) $message->from_name,
            'recipients'          => $message->recipients ?? ['to' => [], 'cc' => [], 'bcc' => [], 'reply_to' => []],
            'content_type'        => (string) $message->content_type,
            'headers'             => (new Redactor())->redactHeaders((string) $message->headers),
            'body'                => $message->body,
            'alt_body'            => $message->alt_body,
            'attachments'         => $message->attachments ?? [],
            'provider_message_id' => $message->provider_message_id,
            'attempt_log'         => $attemptLog,
        ];
    }

    /**
     * The detail exposed to AI ability consumers, with recipient addresses masked throughout the payload.
     *
     * @since 1.0.0
     * @return array<string, mixed>
     */
    public static function abilityDetail(Message $message): array
    {
        return self::maskAbilityValue(self::detail($message));
    }

    /**
     * Mask email addresses in a string so headers and delivery errors cannot re-expose a recipient.
     *
     * @since 1.0.0
     */
    public static function maskAbilityText(string $value): string
    {
        return (string) preg_replace_callback(
            '/[A-Z0-9._%+-]+@[A-Z0-9.-]+/i',
            static fn (array $match): string => DeliveryService::mask($match[0]),
            $value
        );
    }

    /**
     * Apply the AI-output email masking policy recursively.
     *
     * @since 1.0.0
     * @param array<string, mixed> $value
     * @return array<string, mixed>
     */
    protected static function maskAbilityValue(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_string($item)) {
                $value[$key] = self::maskAbilityText($item);
            } elseif (is_array($item)) {
                $value[$key] = self::maskAbilityValue($item);
            }
        }

        return $value;
    }

    /**
     * @since 0.1.0
     * @param array<string, mixed> $attempt
     * @return array<string, mixed>
     */
    public static function attempt(array $attempt, int $index = 0): array
    {
        $number = (int) ($attempt['number'] ?? $attempt['attempt_number'] ?? ($index + 1));

        return [
            'id'                  => $number,
            'number'              => $number,
            'kind'                => (string) ($attempt['kind'] ?? 'initial'),
            'status'              => (string) ($attempt['status'] ?? Message::FAILED),
            'connection_id'       => isset($attempt['connection_id']) ? (int) $attempt['connection_id'] : null,
            'connection_name'     => (string) ($attempt['connection_name'] ?? ''),
            'mailer'              => (string) ($attempt['mailer'] ?? ''),
            'error_class'         => isset($attempt['error_class']) ? (string) $attempt['error_class'] : null,
            'error_code'          => isset($attempt['error_code']) ? (string) $attempt['error_code'] : null,
            'error'               => isset($attempt['error']) ? (string) $attempt['error'] : (isset($attempt['error_message']) ? (string) $attempt['error_message'] : null),
            'details'             => isset($attempt['details']) ? (string) $attempt['details'] : null,
            'provider_message_id' => isset($attempt['provider_message_id']) ? (string) $attempt['provider_message_id'] : null,
            'duration_ms'         => (int) ($attempt['duration_ms'] ?? 0),
            'created_at'          => self::time($attempt['created_at'] ?? null),
        ];
    }

    /**
     * `plugin:contact-form-7` → type, slug and the plugin's display name.
     *
     * @since 0.1.0
     * @return array{type: string, slug: string, name: string}
     */
    public static function source(string $source): array
    {
        if ($source === '' || $source === 'core') {
            return ['type' => 'core', 'slug' => 'core', 'name' => 'WordPress'];
        }

        [$type, $slug] = array_pad(explode(':', $source, 2), 2, '');

        if ($type === 'maze-smtp') {
            return ['type' => $type, 'slug' => $slug, 'name' => 'MazeSMTP: ' . $slug];
        }

        $name = $slug;
        if ($type === 'plugin') {
            $name = self::pluginNames()[$slug] ?? $slug;
        } elseif ($type === 'theme') {
            $theme = wp_get_theme($slug);
            $name  = $theme->exists() ? (string) $theme->get('Name') : $slug;
        }

        return ['type' => $type, 'slug' => $slug, 'name' => $name];
    }

    /**
     * @since 0.1.0
     */
    public static function time(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $time = $value instanceof \DateTimeInterface ? $value : new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));

        return $time->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * @return array<string, string> Folder → plugin name.
     */
    protected static function pluginNames(): array
    {
        if (self::$pluginNames === null) {
            if (!function_exists('get_plugins')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            self::$pluginNames = [];
            foreach (get_plugins() as $file => $data) {
                $directory = explode('/', (string) $file, 2)[0];
                if ($directory !== '') {
                    self::$pluginNames[$directory] = (string) ($data['Name'] ?? '');
                }
            }
        }

        return self::$pluginNames;
    }
}
