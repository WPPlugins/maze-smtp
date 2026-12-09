<?php
/**
 * Message model.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Models;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\Eloquent\Model;

/**
 * One `wp_mail()` call and where it is in the delivery lifecycle.
 *
 * @since 0.1.0
 *
 * @property int                       $id
 * @property string                    $status
 * @property int|null                  $connection_id
 * @property string|null               $subject
 * @property string|null               $from_email
 * @property string|null               $from_name
 * @property string|null               $to_list
 * @property array<string, list<string>>|null $recipients
 * @property string|null               $content_type
 * @property string|null               $headers
 * @property string|null               $body
 * @property string|null               $alt_body
 * @property list<array{name: string, size: int|null}>|null $attachments
 * @property string|null               $source
 * @property int                       $attempt_count
 * @property int                       $retry_count
 * @property list<array<string, mixed>>|null $attempt_log
 * @property string|null               $next_attempt_at
 * @property string|null               $claimed_at
 * @property string|null               $error_class
 * @property string|null               $last_error
 * @property string|null               $provider_message_id
 * @property string|null               $idempotency_key
 * @property string|null               $idempotency_body_hash
 * @property int|null                  $idempotency_connection_id
 * @property string|null               $idempotency_started_at
 * @property string|null               $idempotency_state
 * @property string|null               $idempotency_request
 * @property array<string, mixed>|null $payload
 * @property string|null               $sent_at
 * @property string|null               $created_at
 */
class Message extends Model
{
    /** Accepted and being sent in this request. */
    public const PENDING = 'pending';

    /** Claimed by the retry worker and being sent. */
    public const SENDING = 'sending';

    /** Waiting for the retry due at `next_attempt_at`. */
    public const RETRY_SCHEDULED = 'retry_scheduled';

    /** Accepted by the transport or provider. */
    public const DELIVERED = 'delivered';

    /** Final: retries exhausted or a permanent failure. */
    public const FAILED = 'failed';

    /** Captured in simulation mode; nothing left the site. */
    public const SIMULATED = 'simulated';

    /** @var list<string> */
    public const STATUSES = [self::PENDING, self::SENDING, self::RETRY_SCHEDULED, self::DELIVERED, self::FAILED, self::SIMULATED];

    /** @var list<string> States a message never leaves. */
    public const FINAL_STATUSES = [self::DELIVERED, self::FAILED, self::SIMULATED];

    protected string $table = 'maze_smtp_messages';

    protected array $fillable = [
        'status', 'connection_id', 'subject', 'from_email', 'from_name', 'to_list', 'recipients', 'content_type',
        'headers', 'body', 'alt_body', 'attachments', 'source', 'attempt_count', 'retry_count', 'next_attempt_at',
        'claimed_at', 'error_class', 'last_error', 'provider_message_id', 'payload', 'attempt_log', 'sent_at',
        'idempotency_key', 'idempotency_body_hash', 'idempotency_connection_id', 'idempotency_started_at',
        'idempotency_state', 'idempotency_request',
    ];

    protected array $casts = [
        'id'            => 'int',
        'connection_id' => 'int',
        'idempotency_connection_id' => 'int',
        'recipients'    => 'array',
        'attachments'   => 'array',
        'payload'       => 'array',
        'attempt_log'   => 'array',
        'attempt_count' => 'int',
        'retry_count'   => 'int',
    ];

    /**
     * Whether the message has reached a state it never leaves.
     *
     * @since 0.1.0
     */
    public function isFinal(): bool
    {
        return in_array($this->status, self::FINAL_STATUSES, true);
    }
}
