<?php
/**
 * The outcome of one send.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

/**
 * What a transport reports after one attempt.
 *
 * @since 0.1.0
 */
final class TransportResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly ?FailureClass $failure = null,
        public readonly string $error = '',
        public readonly string $code = '',
        public readonly string $details = '',
        public readonly ?string $providerMessageId = null,
        public readonly ?int $retryAfter = null,
    ) {
    }

    /**
     * @since 0.1.0
     * @param string $details Scrubbed transcript or provider response.
     */
    public static function delivered(string $details = '', ?string $providerMessageId = null): self
    {
        return new self(true, null, '', '', $details, $providerMessageId);
    }

    /**
     * @since 0.1.0
     * @param string $code       SMTP reply code or HTTP status, when known.
     * @param ?int   $retryAfter Seconds the provider asked the sender to wait before a retry, when it said so.
     */
    public static function failed(FailureClass $failure, string $error, string $code = '', string $details = '', ?int $retryAfter = null): self
    {
        return new self(false, $failure, $error, $code, $details, null, $retryAfter);
    }
}
