<?php
/**
 * A wp_mail() call as data.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

/**
 * The arguments of one `wp_mail()` call after the `wp_mail` filter, normalised the way core normalises them. It is
 * what a retry replays, so it carries only JSON-safe values.
 *
 * @since 0.1.0
 */
final class MailMessage
{
    /**
     * @param list<string>          $to          Recipient strings as given (`a@b.c` or `Name <a@b.c>`).
     * @param list<string>          $headers     Header lines as given.
     * @param array<int|string, string> $attachments File paths; a string key is the attachment's file name.
     * @param array<int|string, string> $embeds      Inline image paths keyed by content id (WordPress 6.9+).
     */
    public function __construct(
        public readonly array $to,
        public readonly string $subject,
        public readonly string $body,
        public readonly array $headers = [],
        public readonly array $attachments = [],
        public readonly array $embeds = [],
    ) {
    }

    /**
     * Build from the `$atts` array that `pre_wp_mail` receives.
     *
     * @since 0.1.0
     * @param array<string, mixed> $atts
     */
    public static function fromAtts(array $atts): self
    {
        $to = $atts['to'] ?? [];
        if (!is_array($to)) {
            $to = explode(',', (string) $to);
        }

        $headers = $atts['headers'] ?? [];
        if (!is_array($headers)) {
            $headers = $headers === '' ? [] : explode("\n", str_replace("\r\n", "\n", (string) $headers));
        }

        $attachments = $atts['attachments'] ?? [];
        if (!is_array($attachments)) {
            $attachments = $attachments === '' ? [] : explode("\n", str_replace("\r\n", "\n", (string) $attachments));
        }

        $embeds = $atts['embeds'] ?? [];
        if (!is_array($embeds)) {
            $embeds = $embeds === '' ? [] : explode("\n", str_replace("\r\n", "\n", (string) $embeds));
        }

        return new self(
            array_values(array_filter(array_map(static fn ($v): string => trim((string) $v), $to), static fn (string $v): bool => $v !== '')),
            (string) ($atts['subject'] ?? ''),
            (string) ($atts['message'] ?? ''),
            array_values(array_filter(array_map(static fn ($v): string => (string) $v, $headers), static fn (string $v): bool => trim($v) !== '')),
            array_filter(array_map(static fn ($v): string => (string) $v, $attachments), static fn (string $v): bool => trim($v) !== ''),
            array_filter(array_map(static fn ($v): string => (string) $v, $embeds), static fn (string $v): bool => trim($v) !== ''),
        );
    }

    /**
     * Rebuild from a stored payload.
     *
     * @since 0.1.0
     * @param array<string, mixed> $payload
     */
    public static function fromPayload(array $payload): self
    {
        return self::fromAtts($payload);
    }

    /**
     * The `wp_mail()` argument array (also the stored payload and the data core passes to `wp_mail_succeeded`).
     *
     * @since 0.1.0
     * @return array{to: list<string>, subject: string, message: string, headers: list<string>, attachments: array<int|string, string>, embeds: array<int|string, string>}
     */
    public function toAtts(): array
    {
        return [
            'to'          => $this->to,
            'subject'     => $this->subject,
            'message'     => $this->body,
            'headers'     => $this->headers,
            'attachments' => $this->attachments,
            'embeds'      => $this->embeds,
        ];
    }
}
