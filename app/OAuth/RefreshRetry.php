<?php
/**
 * Retries a token refresh that failed for a temporary reason.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\OAuth;

defined('ABSPATH') || exit;

use Closure;
use MazeSmtp\Mail\FailureClass;

/**
 * Up to three attempts with exponential backoff (about 1 s, then 2 s) and ±10% jitter. A failure that means the
 * sign-in is gone is never retried. Only the background job calls this: the backoff blocks the request.
 *
 * @since 1.2.0
 */
final class RefreshRetry
{
    public const MAX_ATTEMPTS = 3;

    public const INITIAL_BACKOFF_MS = 1000;

    public const MAX_BACKOFF_MS = 8000;

    /**
     * Waits for the given number of milliseconds. Tests replace it so they do not sleep.
     *
     * @var Closure(int): void
     */
    public Closure $pause;

    public function __construct()
    {
        $this->pause = static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };
    }

    /**
     * Run one refresh until it succeeds, fails for good, or runs out of attempts.
     *
     * @since 1.2.0
     * @param callable(): array<string, mixed> $attempt Returns `['ok' => true, ...]` or `['ok' => false, 'code' => ..., 'message' => ...]`.
     * @return array{ok: bool, result: array<string, mixed>, attempts: int}
     */
    public function run(callable $attempt): array
    {
        $result = [];
        $made   = 0;

        for ($made = 1; $made <= self::MAX_ATTEMPTS; $made++) {
            $result = $attempt();
            if (($result['ok'] ?? false) === true) {
                return ['ok' => true, 'result' => $result, 'attempts' => $made];
            }

            $failure = OAuthErrorClassifier::classify((string) ($result['code'] ?? ''), (string) ($result['message'] ?? ''))['failure'];
            if ($failure === FailureClass::Auth || !$failure->isRetryable() || $made === self::MAX_ATTEMPTS) {
                break;
            }

            ($this->pause)($this->backoff($made));
        }

        return ['ok' => false, 'result' => $result, 'attempts' => $made];
    }

    /**
     * The wait before the next attempt, in milliseconds: 1 s, 2 s, 4 s, capped at 8 s, with ±10% jitter.
     *
     * @since 1.2.0
     */
    public function backoff(int $attempt): int
    {
        $base   = min(self::INITIAL_BACKOFF_MS << max(0, $attempt - 1), self::MAX_BACKOFF_MS);
        $jitter = intdiv($base * random_int(-10, 10), 100);

        return max(0, $base + $jitter);
    }
}
