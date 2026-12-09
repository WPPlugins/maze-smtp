<?php
/**
 * Failure classes.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

/**
 * Why an attempt failed, and whether trying again can help.
 *
 * Connection-side classes are temporary: the fallback connection and the retries may succeed. Message-side classes
 * are permanent: the same message would be refused again, so it fails at once.
 *
 * @since 0.1.0
 */
enum FailureClass: string
{
    /** Credentials refused. Another connection may work; the same one may after the owner fixes it. */
    case Auth = 'auth';

    /** Could not connect, TLS failed, timed out, or the local mail function is unavailable. */
    case Connection = 'connection';

    /** The server or provider asked to slow down. */
    case RateLimited = 'rate_limited';

    /** The server or provider had a temporary problem (SMTP 4xx, HTTP 5xx). */
    case Server = 'server';

    /** The connection is disabled, incomplete or missing. */
    case Config = 'config';

    /** Every recipient was refused, or no valid recipient was given. */
    case RecipientRejected = 'recipient_rejected';

    /** The message itself was refused (size, content, policy, sender not allowed). */
    case ContentRejected = 'content_rejected';

    /** An attachment could not be read. */
    case AttachmentMissing = 'attachment_missing';

    /** Anything not recognised; treated as temporary. */
    case Unknown = 'unknown';

    /**
     * The request may have reached the provider before the attempt failed (a timeout or a broken connection after the
     * send), so the provider may already have accepted the message. Not retried, and no other connection sends it: a
     * second try could deliver the message twice. The owner decides whether to send it again.
     *
     * @since 1.5.0
     */
    case OutcomeUnknown = 'outcome_unknown';

    /**
     * Whether another try (fallback or retry) can succeed.
     *
     * @since 0.1.0
     */
    public function isRetryable(): bool
    {
        return match ($this) {
            self::RecipientRejected, self::ContentRejected, self::AttachmentMissing, self::OutcomeUnknown => false,
            default => true,
        };
    }
}
