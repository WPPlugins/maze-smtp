<?php
/**
 * The outcome of one outgoing HTTP request.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Support\Http;

defined('ABSPATH') || exit;

/**
 * What an {@see HttpClient} returns: the status, the body and a transport error when the request never got an answer.
 *
 * @since 1.2.0
 */
final class HttpResponse
{
    /**
     * @param array<string, string> $headers Response headers, lower-cased names. Empty when the caller did not need them.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly ?string $error = null,
        public readonly array $headers = [],
    ) {
    }

    /**
     * One response header by its name (case-insensitive), or an empty string.
     *
     * @since 1.4.0
     */
    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    /**
     * A response that never arrived (DNS, timeout, TLS).
     *
     * @since 1.2.0
     */
    public static function unreachable(string $error): self
    {
        return new self(0, '', $error);
    }

    /**
     * @since 1.2.0
     */
    public function failed(): bool
    {
        return $this->error !== null;
    }

    /**
     * The status is 2xx and the request reached the server.
     *
     * @since 1.2.0
     */
    public function successful(): bool
    {
        return !$this->failed() && $this->status >= 200 && $this->status < 300;
    }

    /**
     * The JSON body as an array, or an empty array when it is not a JSON object.
     *
     * @since 1.2.0
     * @return array<string, mixed>
     */
    public function json(): array
    {
        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : [];
    }
}
