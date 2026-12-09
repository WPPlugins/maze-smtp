<?php
/**
 * A connection type whose provider keeps an idempotency key for each message.
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Transports;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\FailureClass;

/**
 * A transport whose provider does not send a message twice when the same key comes again, for a limited time. A message
 * whose request may have reached the provider stays on this connection, because only its key can stop a second copy.
 *
 * @since 1.5.0
 */
interface IdempotentTransport
{
    /**
     * Whether a failed request may have reached the provider. `$code` is the HTTP status or the SMTP reply, when known.
     *
     * @since 1.5.0
     */
    public function holdsAfter(FailureClass $failure, string $code): bool;

    /**
     * Seconds for which the provider keeps a key and answers a repeat with the first result.
     *
     * @since 1.5.0
     */
    public function keyLifetime(): int;
}
