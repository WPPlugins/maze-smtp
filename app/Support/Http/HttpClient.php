<?php
/**
 * The outgoing HTTP contract used by the Google and Microsoft 365 sign-ins and their API calls.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Support\Http;

defined('ABSPATH') || exit;

/**
 * Makes HTTP requests on behalf of MazeSMTP. Tests replace it with a fake; production uses WordPress's HTTP API.
 *
 * @since 1.2.0
 */
interface HttpClient
{
    /**
     * @since 1.2.0
     * @param array{timeout?: int, headers?: array<string, string>, body?: string|array<string, mixed>} $args
     */
    public function post(string $url, array $args = []): HttpResponse;

    /**
     * @since 1.2.0
     * @param array{timeout?: int, headers?: array<string, string>} $args
     */
    public function get(string $url, array $args = []): HttpResponse;
}
