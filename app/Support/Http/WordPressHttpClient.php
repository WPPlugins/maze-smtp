<?php
/**
 * HTTP client on top of WordPress's HTTP API.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Support\Http;

defined('ABSPATH') || exit;

/**
 * Sends requests with `wp_remote_post()` and `wp_remote_get()`, so proxies, timeouts and SSL settings follow the
 * site. Redirects are not followed: none of the endpoints MazeSMTP calls redirects.
 *
 * @since 1.2.0
 */
final class WordPressHttpClient implements HttpClient
{
    /** Seconds to wait for a provider when the caller gives no timeout. */
    public const DEFAULT_TIMEOUT = 15;

    public function post(string $url, array $args = []): HttpResponse
    {
        $response = wp_remote_post($url, $this->options($args));

        return $this->wrap($response);
    }

    public function get(string $url, array $args = []): HttpResponse
    {
        $response = wp_remote_get($url, $this->options($args));

        return $this->wrap($response);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function options(array $args): array
    {
        return [
            'timeout'     => (int) ($args['timeout'] ?? self::DEFAULT_TIMEOUT),
            'redirection' => 0,
            'headers'     => $args['headers'] ?? [],
            'body'        => $args['body'] ?? null,
        ];
    }

    /**
     * @param mixed $response A `WP_Error` or the response array WordPress returns.
     */
    private function wrap(mixed $response): HttpResponse
    {
        if (is_wp_error($response)) {
            return HttpResponse::unreachable($response->get_error_message());
        }

        $headers = [];
        foreach (wp_remote_retrieve_headers($response) as $name => $value) {
            $headers[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : (string) $value;
        }

        return new HttpResponse(
            (int) wp_remote_retrieve_response_code($response),
            (string) wp_remote_retrieve_body($response),
            null,
            $headers,
        );
    }
}
