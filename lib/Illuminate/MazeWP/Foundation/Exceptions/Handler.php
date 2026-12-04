<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Foundation\Exceptions;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Foundation\Application;
use Illuminate\MazeSmtp\Http\JsonResponse;
use Illuminate\MazeSmtp\Http\Request;
use Illuminate\MazeSmtp\Http\Response;
use Throwable;

// Laravel 13.x: Illuminate\Foundation\Exceptions\Handler
/**
 * Reports a throwable to the plugin's `core` log channel (PHP's error log while that channel is off) and
 * renders it as a response: an exception code from 400 to 599 is the status, anything else is 500, and a
 * 5xx answer carries no internals unless WP_DEBUG and WP_DEBUG_DISPLAY are on and the user can manage_options.
 */
class Handler
{
    /**
     * The application instance.
     */
    protected Application $app;

    /**
     * Exceptions that are an answer to the caller rather than a fault: invalid input, a missing
     * record, a refused action. They are rendered, never reported.
     *
     * @since 0.2.0
     *
     * @var list<class-string<Throwable>>
     */
    protected array $dontReport = [
        \Illuminate\MazeSmtp\Validation\ValidationException::class,
        \Illuminate\MazeSmtp\Database\Eloquent\ModelNotFoundException::class,
        \Illuminate\MazeSmtp\Auth\Access\AuthorizationException::class,
    ];

    /**
     * Create a new exception handler instance.
     */
    public function __construct(Application $app)
    {
        $this->app = $app;
    }

    /**
     * Report an exception: to the `core` log channel when a site has switched it on, otherwise to
     * PHP's error log as before — the framework writes no file of its own by default. Exceptions
     * listed in {@see $dontReport} are not reported.
     *
     * @since 0.2.0 Skips the exceptions listed in `$dontReport`.
     */
    public function report(Throwable $e): void
    {
        foreach ($this->dontReport as $class) {
            if ($e instanceof $class) {
                return;
            }
        }

        try {
            $logger = $this->app->make(\Illuminate\MazeSmtp\Log\Logger::class);
            if ($logger->isEnabled()) {
                $logger->error($e->getMessage(), ['exception' => $e]);
                return;
            }
        } catch (\Throwable) {
            // intentionally silent: the logger itself failed; PHP's error log below still records the exception.
        }

        error_log('Illuminate Maze Error: ' . \Illuminate\MazeSmtp\WordPress\Log\Formatter::escape(substr(\Illuminate\MazeSmtp\WordPress\Log\Formatter::scrub($e->getMessage()), 0, 8192))); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the core log channel is off; PHP's own log keeps the report.
    }

    /**
     * Render an exception into an HTTP response.
     */
    public function render(Request $request, Throwable $e): Response|JsonResponse
    {
        // Force JSON response for REST API requests, AJAX, or JSON-expecting clients
        if ($request->expectsJson() || $this->isRestRequest() || $this->isRestPath($request)) {
            return $this->renderJson($e);
        }

        // Render HTML error page
        // For now, simple output, but could load a view
        return new Response(
            $this->renderHtml($e),
            $this->getStatusCode($e)
        );
    }

    /**
     * Determine if the current request is a REST API request.
     *
     * @since 0.2.0 Asks WordPress instead of reading the request URI.
     */
    protected function isRestRequest(): bool
    {
        return (\defined('REST_REQUEST') && REST_REQUEST)
            || (\function_exists('wp_is_json_request') && wp_is_json_request());
    }

    /**
     * Whether the request being answered is addressed to the REST API: a request built by
     * {@see Request::fromWpRest()} carries the REST path, including on an internal dispatch
     * (`rest_do_request()`) where WordPress defines no `REST_REQUEST`.
     *
     * @since 0.2.0
     */
    protected function isRestPath(Request $request): bool
    {
        $prefix = \function_exists('rest_get_url_prefix') ? trim((string) rest_get_url_prefix(), '/') : 'wp-json';

        return str_starts_with($request->path(), '/' . $prefix . '/');
    }

    /**
     * Render JSON error response.
     *
     * The message never shows an internal class name or database text: a missing record answers
     * 404 with the code `not_found` and "Not found.", and an answer with status 500 or above says
     * "Something went wrong on the server." unless debug mode is on. {@see messageFor()} supplies
     * an app's own sentence instead.
     *
     * @since 0.2.0 `not_found`, the server-error sentence and {@see messageFor()}.
     */
    protected function renderJson(Throwable $e): JsonResponse
    {
        // ValidationException gets special treatment
        if ($e instanceof \Illuminate\MazeSmtp\Validation\ValidationException) {
            return JsonResponse::validationError($e->errors(), $e->getMessage());
        }

        $payload = [
            'success' => false,
            'message' => $this->messageFor($e) ?? $this->defaultMessage($e),
        ];

        if ($e instanceof \Illuminate\MazeSmtp\Database\Eloquent\ModelNotFoundException) {
            $payload['code'] = 'not_found';
        }

        if ($this->showsDetails()) {
            $payload['exception'] = get_class($e);
            $payload['file'] = $e->getFile();
            $payload['line'] = $e->getLine();
            $payload['trace'] = explode("\n", $e->getTraceAsString());
        }

        return new JsonResponse($payload, $this->getStatusCode($e));
    }

    /**
     * The sentence an error answer shows for an exception, in the app's own words and language;
     * null leaves the framework's default ({@see defaultMessage()}). Override it to name what was
     * not found ("This person does not exist.") or to translate the server-error sentence.
     *
     * @since 0.2.0
     *
     * @param Throwable $e The exception being rendered.
     * @return string|null
     */
    protected function messageFor(Throwable $e): ?string
    {
        return null;
    }

    /**
     * The framework's sentence for an exception: "Not found." for a missing record, "Something
     * went wrong on the server." for a server error outside debug mode, else the exception's own
     * message.
     *
     * @since 0.2.0
     *
     * @param Throwable $e The exception being rendered.
     * @return string
     */
    protected function defaultMessage(Throwable $e): string
    {
        if ($e instanceof \Illuminate\MazeSmtp\Database\Eloquent\ModelNotFoundException) {
            return 'Not found.';
        }

        if ($this->getStatusCode($e) >= 500 && !$this->showsDetails()) {
            return 'Something went wrong on the server.';
        }

        return $e->getMessage() ?: 'Internal Server Error';
    }

    /**
     * Render HTML error page.
     *
     * @since 0.2.0 The message is escaped.
     */
    protected function renderHtml(Throwable $e): string
    {
        $statusCode = $this->getStatusCode($e);
        $message = $e->getMessage();

        if (!$this->showsDetails()) {
            $message = match ($statusCode) {
                404 => 'Not Found',
                403 => 'Forbidden',
                500 => 'Server Error',
                default => 'An error occurred',
            };
        }

        $message = \function_exists('esc_html') ? esc_html($message) : htmlspecialchars($message, ENT_QUOTES, 'UTF-8');

        return "
            <!DOCTYPE html>
            <html>
            <head><title>Error {$statusCode}</title></head>
            <body style='font-family: sans-serif; text-align: center; padding: 50px;'>
                <h1>Error {$statusCode}</h1>
                <p>{$message}</p>
            </body>
            </html>
        ";
    }

    /**
     * Whether an error answer may carry the exception's own message, class, file, line and trace: debug mode,
     * and {@see detailsAllowed()}.
     *
     * @since 0.8.0 Debug mode alone no longer shows them.
     */
    protected function showsDetails(): bool
    {
        return $this->app->isDebug() && static::detailsAllowed();
    }

    /**
     * Whether the site lets the current visitor see error internals: `WP_DEBUG_DISPLAY` is not switched off
     * (WordPress treats an undefined constant as on), and the current user can `manage_options`. A site that runs
     * `WP_DEBUG` with display off, or an anonymous REST caller, gets the generic sentence only.
     *
     * @since 0.8.0
     */
    public static function detailsAllowed(): bool
    {
        if (\defined('WP_DEBUG_DISPLAY') && !\constant('WP_DEBUG_DISPLAY')) {
            return false;
        }

        // Before pluggable.php loads (an error while plugin files are included) there is no current user to ask.
        return \function_exists('current_user_can') && \function_exists('wp_get_current_user') && current_user_can('manage_options');
    }

    /**
     * Get the HTTP status code for the exception.
     */
    protected function getStatusCode(Throwable $e): int
    {
        $code = $e->getCode();

        if ($code >= 400 && $code < 600) {
            return $code;
        }

        return 500;
    }
}
