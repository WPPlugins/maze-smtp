<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Http;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Foundation\Http\FormRequest;
use Illuminate\MazeSmtp\Validation\ValidationException;

// Laravel 13.x: Illuminate\Http\Request
/**
 * One REST request to the plugin, built from WordPress's `WP_REST_Request` (never from PHP's globals):
 * query, body, JSON, files, headers and route parameters behind Laravel's accessors.
 */
class Request
{
    /**
     * The request GET parameters.
     *
     * @var array<string, mixed>
     */
    protected array $query;

    /**
     * The request POST parameters.
     *
     * @var array<string, mixed>
     */
    protected array $request;

    /**
     * The request headers.
     *
     * @var array<string, string>
     */
    protected array $headers;

    /**
     * The request cookies.
     *
     * @var array<string, string>
     */
    protected array $cookies;

    /**
     * The request files.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $files;

    /**
     * The server parameters.
     *
     * @var array<string, mixed>
     */
    protected array $server;

    /**
     * The raw request body.
     */
    protected ?string $content = null;

    /**
     * The JSON decoded content.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $json = null;

    /**
     * Custom attributes.
     *
     * @var array<string, mixed>
     */
    protected array $attributes = [];

    /**
     * The route parameters.
     *
     * @var array<string, mixed>
     */
    protected array $routeParams = [];

    /**
     * Create a new request instance.
     */
    public function __construct(
        array $query = [],
        array $request = [],
        array $cookies = [],
        array $files = [],
        array $server = [],
        ?string $content = null
    ) {
        $this->query = $query;
        $this->request = $request;
        $this->cookies = $cookies;
        $this->files = $files;
        $this->server = $server;
        $this->content = $content;
        $this->headers = $this->parseHeaders($server);
    }

    /**
     * Create an instance of this class carrying another request's state.
     *
     * Used to build a FormRequest subclass from the request the router is dispatching, so
     * the subclass validates the same query, body, JSON, route parameters and headers.
     */
    public static function createFrom(Request $from): static
    {
        $request = new static(
            $from->query,
            $from->request,
            $from->cookies,
            $from->files,
            $from->server,
            $from->content
        );

        $request->headers     = $from->headers;
        $request->json        = $from->json;
        $request->attributes  = $from->attributes;
        $request->routeParams = $from->routeParams;

        return $request;
    }

    // Differs from Laravel: the request is built from WordPress's WP_REST_Request, never captured from PHP's globals
    /**
     * Create a request from the one WordPress's REST server built for this call.
     *
     * Everything comes from `WP_REST_Request`, which WordPress has already parsed and unslashed:
     * the query, the form and JSON bodies, the raw body (a provider webhook signs exactly those
     * bytes), uploaded files, the headers and the route's URL parameters. The same values arrive
     * whether the call is a real HTTP request or an internal dispatch (`rest_do_request()`, the
     * batch endpoint, WP-CLI), and no superglobal is read, apart from the client address, which
     * `WP_REST_Request` does not carry and which is kept only when it is a valid IP address.
     *
     * @since 0.2.0
     *
     * @param \WP_REST_Request $wpRequest The request WordPress is dispatching.
     * @return static
     */
    public static function fromWpRest(\WP_REST_Request $wpRequest): static
    {
        $route  = (string) $wpRequest->get_route();
        $prefix = \function_exists('rest_get_url_prefix') ? trim((string) rest_get_url_prefix(), '/') : 'wp-json';
        $query  = $wpRequest->get_query_params();
        if (method_exists($wpRequest, 'get_default_params')) {
            $query = array_replace($wpRequest->get_default_params(), $query);
        }

        $server = [
            'REQUEST_METHOD' => strtoupper((string) $wpRequest->get_method()),
            'REQUEST_URI'    => '/' . $prefix . $route . ($query !== [] ? '?' . http_build_query($query) : ''),
        ];

        // WordPress stores header names lower-cased with underscores (`content_type`, `user_agent`).
        foreach ($wpRequest->get_headers() as $name => $values) {
            $key   = strtoupper((string) $name);
            $value = implode(', ', array_map('strval', (array) $values));
            $server[\in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'], true) ? $key : 'HTTP_' . $key] = $value;
        }

        if (\function_exists('is_ssl') && is_ssl()) {
            $server['HTTPS'] = 'on';
        }

        if (isset($_SERVER['REMOTE_ADDR']) && \is_string($_SERVER['REMOTE_ADDR']) && \function_exists('wp_unslash')) {
            $address = filter_var(sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])), FILTER_VALIDATE_IP);
            if (\is_string($address)) {
                $server['REMOTE_ADDR'] = $address;
            }
        }

        $content = (string) $wpRequest->get_body();
        $body    = $wpRequest->get_body_params();
        $files   = $wpRequest->get_file_params();

        $request = new static(
            $query,
            $body,
            [],
            $files,
            $server,
            $content !== '' ? $content : null
        );

        $json = $wpRequest->get_json_params();
        if ($json instanceof \WP_Error || ($json !== null && !is_array($json))) {
            throw new \RuntimeException('Malformed JSON request body; expected an object or array.', 400);
        }
        if (\is_array($json)) {
            $request->setJsonParams($json);
        }

        if ($request->isJson()) {
            $request->json();
        }
        $request->setRouteParams($wpRequest->get_url_params());

        return $request;
    }

    /**
     * Parse headers from server array.
     *
     * @return array<string, string>
     */
    protected function parseHeaders(array $server): array
    {
        $headers = [];

        foreach ($server as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace('_', '-', substr($key, 5));
                $headers[strtolower($name)] = $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'])) {
                $name = str_replace('_', '-', $key);
                $headers[strtolower($name)] = $value;
            }
        }

        return $headers;
    }

    /**
     * Get the request method.
     */
    public function method(): string
    {
        $method = strtoupper($this->server['REQUEST_METHOD'] ?? 'GET');

        // Check for method override
        if ($method === 'POST') {
            $override = $this->headers['x-http-method-override'] ?? $this->input('_method');
            if ($override !== null) {
                if (!is_string($override) || !in_array(strtoupper($override), ['PUT', 'PATCH', 'DELETE'], true)) {
                    throw new \RuntimeException('Invalid HTTP method override.', 400);
                }
                $method = strtoupper($override);
            }
        }

        return $method;
    }

    /**
     * Check if the request matches a method.
     */
    public function isMethod(string $method): bool
    {
        return $this->method() === strtoupper($method);
    }

    /**
     * Get the request path.
     */
    public function path(): string
    {
        $path = wp_parse_url($this->server['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        return $path ?: '/';
    }

    /**
     * Get the full URL.
     */
    public function fullUrl(): string
    {
        $scheme = $this->isSecure() ? 'https' : 'http';
        $host = $this->header('host', 'localhost');
        $uri = $this->server['REQUEST_URI'] ?? '/';

        return "{$scheme}://{$host}{$uri}";
    }

    /**
     * Get the URL without query string.
     */
    public function url(): string
    {
        return strtok($this->fullUrl(), '?') ?: $this->fullUrl();
    }

    /**
     * Check if request is HTTPS.
     */
    public function isSecure(): bool
    {
        if (in_array(strtolower((string) ($this->server['HTTPS'] ?? '')), ['on', '1'], true)) {
            return true;
        }
        $remote = $this->validIp($this->server['REMOTE_ADDR'] ?? null);
        return $remote !== null
            && $this->isTrustedProxy($remote, [...static::$trustedProxies, ...static::siteTrustedProxies()])
            && strtolower((string) $this->header('x-forwarded-proto')) === 'https';
    }

    /**
     * Check if request is AJAX.
     */
    public function isAjax(): bool
    {
        return $this->header('x-requested-with') === 'XMLHttpRequest';
    }

    /**
     * Check if request expects JSON response.
     */
    public function expectsJson(): bool
    {
        return str_contains($this->header('accept', ''), 'application/json')
            || $this->isAjax();
    }

    /**
     * Alias for expectsJson() (Laravel compatibility).
     */
    public function wantsJson(): bool
    {
        return $this->expectsJson();
    }

    /**
     * Determine if the request path matches a given pattern.
     */
    public function is(string ...$patterns): bool
    {
        $path = trim($this->path(), '/');

        foreach ($patterns as $pattern) {
            $pattern = trim($pattern, '/');
            $regex = str_replace(['\*', '\{[^}]+\}'], ['.*', '[^/]+'], preg_quote($pattern, '#'));
            if (preg_match('#^' . $regex . '$#i', $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if request has JSON content type.
     */
    public function isJson(): bool
    {
        return str_contains($this->header('content-type', ''), 'application/json');
    }

    /**
     * Get a header value.
     */
    public function header(string $key, ?string $default = null): ?string
    {
        return $this->headers[strtolower($key)] ?? $default;
    }

    /**
     * Get all headers.
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * Get an input value (POST > GET > default).
     */
    public function input(string $key, mixed $default = null): mixed
    {
        $all = $this->all();
        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    /**
     * Get an input value (alias for {@see input()}, Laravel-style).
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->input($key, $default);
    }

    /**
     * Get a query string value.
     */
    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /**
     * Get a POST value.
     */
    public function post(string $key, mixed $default = null): mixed
    {
        return $this->request[$key] ?? $default;
    }

    /**
     * Get all input data.
     *
     * @param array<string>|null $keys Keys to include
     * @return array<string, mixed>
     */
    public function all(?array $keys = null): array
    {
        $all = array_replace($this->query, $this->request, $this->isJson() || $this->json !== null ? $this->json() : []);

        if ($keys === null) {
            return $all;
        }

        return array_intersect_key($all, array_flip($keys));
    }

    /**
     * Get only specific keys.
     *
     * @param array<string> $keys
     * @return array<string, mixed>
     */
    public function only(array $keys): array
    {
        return $this->all($keys);
    }

    /**
     * Get all except specific keys.
     *
     * @param array<string> $keys
     * @return array<string, mixed>
     */
    public function except(array $keys): array
    {
        return array_diff_key($this->all(), array_flip($keys));
    }

    /**
     * Check if a key exists in the input.
     */
    public function has(string|array $key): bool
    {
        $keys = (array) $key;
        $input = $this->all();

        foreach ($keys as $k) {
            if (!array_key_exists($k, $input)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check if a key is present and not empty.
     */
    public function filled(string|array $key): bool
    {
        $keys = (array) $key;

        foreach ($keys as $k) {
            $value = $this->input($k);
            if ($value === null || $value === '' || $value === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get JSON body data.
     *
     * @return array<string, mixed>
     */
    public function json(): array
    {
        if ($this->json === null && $this->content !== null && $this->content !== '') {
            try {
                $value = json_decode($this->content, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new \RuntimeException('Malformed JSON request body.', 400, $e); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            }
            if (!is_array($value)) {
                throw new \RuntimeException('The JSON request body must be an object or array.', 400);
            }
            $this->json = $value;
        }
        return $this->json ?? [];
    }

    /**
     * Set decoded JSON body (used when building from WP_REST_Request; php://input may already be consumed).
     *
     * @param array<string, mixed> $json
     */
    public function setJsonParams(array $json): static
    {
        $this->json = $json;

        return $this;
    }

    /**
     * Set the raw request body (used when building from WP_REST_Request, which already holds it; a
     * webhook signature is computed over these exact bytes).
     */
    public function setContent(?string $content): static
    {
        $this->content = $content;
        $this->json    = null;

        return $this;
    }

    /**
     * Merge into POST parameters (form body).
     *
     * @param array<string, mixed> $data
     */
    public function mergeRequest(array $data): static
    {
        $this->request = array_merge($this->request, $data);

        return $this;
    }

    /**
     * Merge into the query parameters; a key given here replaces the current one.
     *
     * @since 0.2.0
     *
     * @param array<string, mixed> $data
     */
    public function mergeQuery(array $data): static
    {
        $this->query = array_merge($this->query, $data);

        return $this;
    }

    /**
     * Get the raw request body.
     */
    public function getContent(): ?string
    {
        return $this->content;
    }

    /**
     * Get a cookie value.
     */
    public function cookie(string $key, ?string $default = null): ?string
    {
        return $this->cookies[$key] ?? $default;
    }

    /**
     * Get an uploaded file.
     *
     * @return array<string, mixed>|null
     */
    public function file(string $key): ?array
    {
        return $this->files[$key] ?? null;
    }

    /**
     * Check if a file was uploaded.
     */
    public function hasFile(string $key): bool
    {
        $file = $this->file($key);
        return $file !== null && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    }

    /**
     * Proxy addresses whose `X-Forwarded-For` header is believed; `*` trusts whatever connects.
     *
     * @since 0.2.0
     * @var list<string>
     */
    protected static array $trustedProxies = [];

    /**
     * Set the proxies whose `X-Forwarded-For` header {@see ip()} believes (exact addresses, or `*`), for this
     * plugin only: each plugin's copy of the framework is its own class, so this never changes another plugin.
     *
     * The site owner sets the list for every plugin at once in wp-config.php, which no plugin can change:
     * `define('ILLUMINATE_MAZE_TRUSTED_PROXIES', '10.0.0.5, 10.0.0.6');` (a comma-separated string or an array).
     *
     * @since 0.2.0
     *
     * @param list<string> $proxies Proxy IP addresses.
     */
    public static function setTrustedProxies(array $proxies): void
    {
        static::$trustedProxies = array_values(array_map('strval', $proxies));
    }

    // Differs from Laravel: the trusted proxies are exact addresses or `*` (no CIDR ranges), also set site-wide by the ILLUMINATE_MAZE_TRUSTED_PROXIES constant
    /**
     * Get the client IP address.
     *
     * This is the connecting address (`REMOTE_ADDR`) unless that address is a trusted proxy; then it is the
     * nearest untrusted address in `X-Forwarded-For`. Without trusted proxies the forwarding headers, which
     * any client can send, are ignored, so they cannot be used to dodge a rate limit or forge a log entry.
     *
     * @since 0.2.0 Forwarding headers are only believed from a trusted proxy.
     */
    public function ip(): ?string
    {
        $remote = $this->validIp($this->server['REMOTE_ADDR'] ?? null);

        $trusted = [...static::$trustedProxies, ...static::siteTrustedProxies()];

        if ($remote === null || !$this->isTrustedProxy($remote, $trusted)) {
            return $remote;
        }

        $forwarded = explode(',', (string) ($this->server['HTTP_X_FORWARDED_FOR'] ?? ''));
        foreach (array_reverse($forwarded) as $candidate) {
            $address = $this->validIp(trim($candidate));
            // `*` vouches for the connecting proxy only; a forwarded hop is skipped when it is listed by address.
            if ($address !== null && !\in_array($address, $trusted, true)) {
                return $address;
            }
        }

        return $remote;
    }

    /**
     * The site owner's list from `ILLUMINATE_MAZE_TRUSTED_PROXIES` (wp-config.php), shared by every plugin.
     *
     * A constant rather than a filter: a filter is open to every plugin, so one plugin adding `*` would make all
     * of them trust forged addresses; a constant defined in wp-config.php is the site owner's alone.
     *
     * @since 0.2.0
     *
     * @return list<string>
     */
    protected static function siteTrustedProxies(): array
    {
        if (!\defined('ILLUMINATE_MAZE_TRUSTED_PROXIES')) {
            return [];
        }

        $value = \constant('ILLUMINATE_MAZE_TRUSTED_PROXIES');
        $list  = \is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map(static fn (mixed $p): string => trim((string) $p), $list), static fn (string $p): bool => $p !== ''));
    }

    /**
     * Whether an address is one of the trusted proxies.
     *
     * @param list<string> $trusted Trusted addresses, or `*`.
     */
    protected function isTrustedProxy(string $address, array $trusted): bool
    {
        return \in_array('*', $trusted, true) || \in_array($address, $trusted, true);
    }

    /**
     * The value as an IP address, or null when it is not one.
     */
    protected function validIp(mixed $value): ?string
    {
        $address = \is_string($value) ? filter_var($value, FILTER_VALIDATE_IP) : false;

        return \is_string($address) ? $address : null;
    }

    /**
     * Get the user agent.
     */
    public function userAgent(): ?string
    {
        return $this->server['HTTP_USER_AGENT'] ?? null;
    }

    /**
     * Get the bearer token from Authorization header.
     */
    public function bearerToken(): ?string
    {
        $header = $this->header('authorization', '');
        if (str_starts_with($header, 'Bearer ')) {
            return substr($header, 7);
        }
        return null;
    }

    /**
     * Set a route parameter.
     */
    public function setRouteParam(string $key, mixed $value): static
    {
        $this->routeParams[$key] = $value;
        return $this;
    }

    /**
     * Get a route parameter.
     */
    public function route(string $key, mixed $default = null): mixed
    {
        return $this->routeParams[$key] ?? $default;
    }

    /**
     * Get a route parameter (Laravel-style alias for {@see route()}).
     */
    public function param(string $key, mixed $default = null): mixed
    {
        return $this->route($key, $default);
    }

    /**
     * Set all route parameters.
     *
     * @param array<string, mixed> $params
     */
    public function setRouteParams(array $params): static
    {
        $this->routeParams = $params;
        return $this;
    }

    /**
     * Get all route parameters.
     *
     * @return array<string, mixed>
     */
    public function routeParams(): array
    {
        return $this->routeParams;
    }

    /**
     * Set a custom attribute.
     */
    public function setAttribute(string $key, mixed $value): static
    {
        $this->attributes[$key] = $value;
        return $this;
    }

    /**
     * Get a custom attribute.
     */
    public function getAttribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    /**
     * Get the current WordPress user.
     */
    public function user(): ?\WP_User
    {
        if (function_exists('wp_get_current_user')) {
            $user = wp_get_current_user();
            return ($user && $user->ID > 0) ? $user : null;
        }
        return null;
    }

    /**
     * Check if user is authenticated.
     */
    public function isAuthenticated(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Validate the request data with the framework's Validator (every rule it supports; an unknown rule throws).
     *
     * @since 0.2.0 Uses the Validator; before, only `required` was checked and every other rule was ignored.
     *
     * @param array<string, string|array<string>> $rules
     * @return array<string, mixed>
     * @throws ValidationException
     */
    public function validate(array $rules): array
    {
        // The one rule engine FormRequest uses too: a rule means the same thing everywhere.
        return \Illuminate\MazeSmtp\Validation\Validator::make($this->all(), $rules)->validated();
    }

    // =========================================================================
    // SECURITY: Sanitization Helpers
    // =========================================================================

    /**
     * Get a sanitized string input (strips tags and encodes special chars).
     */
    public function sanitize(string $key, string $default = ''): string
    {
        $value = $this->input($key, $default);
        if (!is_string($value)) {
            return $default;
        }

        if (function_exists('sanitize_text_field')) {
            return sanitize_text_field($value);
        }

        return htmlspecialchars(wp_strip_all_tags(trim($value)), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Get HTML-sanitized input (allows safe HTML tags).
     */
    public function sanitizeHtml(string $key, string $default = ''): string
    {
        $value = $this->input($key, $default);
        if (!is_string($value)) {
            return $default;
        }

        if (function_exists('wp_kses_post')) {
            return wp_kses_post($value);
        }

        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Get a sanitized email input.
     */
    public function sanitizeEmail(string $key, string $default = ''): string
    {
        $value = $this->input($key, $default);
        if (!is_string($value)) {
            return $default;
        }

        if (function_exists('sanitize_email')) {
            return sanitize_email($value);
        }

        return filter_var($value, FILTER_SANITIZE_EMAIL) ?: $default;
    }

    /**
     * Get a sanitized URL input.
     */
    public function sanitizeUrl(string $key, string $default = ''): string
    {
        $value = $this->input($key, $default);
        if (!is_string($value)) {
            return $default;
        }

        if (function_exists('esc_url_raw')) {
            return esc_url_raw($value);
        }

        return filter_var($value, FILTER_SANITIZE_URL) ?: $default;
    }

    /**
     * Get a sanitized integer input.
     */
    public function sanitizeInt(string $key, int $default = 0): int
    {
        $value = $this->input($key, $default);
        return (int) filter_var($value, FILTER_SANITIZE_NUMBER_INT);
    }

    /**
     * Verify a WordPress nonce.
     */
    public function verifyNonce(string $action, string $nonceKey = '_wpnonce'): bool
    {
        $nonce = $this->input($nonceKey) ?? $this->header('x-wp-nonce');

        if (!$nonce) {
            return false;
        }

        if (function_exists('wp_verify_nonce')) {
            return wp_verify_nonce($nonce, $action) !== false;
        }

        return false;
    }
}
