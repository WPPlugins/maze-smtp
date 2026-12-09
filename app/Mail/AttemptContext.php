<?php
/**
 * The message whose attempt is being sent, and the provider request a key-based provider sends for it.
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

use MazeSmtp\Models\Message;

/**
 * Holds the message of the attempt that is running, so a transport that needs one key per message can read and save
 * it. The first request of a message saves, before anything is sent: its key, the connection, the time, the exact body,
 * a keyed hash of the body (keyed with the API key, so a changed key does not match) and the state (see {@see ProviderKey}).
 * Every later attempt gets the saved body back, so the provider sees the same bytes and the same key.
 *
 * @since 1.5.0
 */
class AttemptContext
{
    /** @since 1.5.0 */
    protected ?Message $message = null;

    /**
     * @since 1.5.0
     */
    public function begin(Message $message): void
    {
        $this->message = $message;
    }

    /**
     * @since 1.5.0
     */
    public function end(): void
    {
        $this->message = null;
    }

    /**
     * The key and the body of this attempt's request. Without a message, a new key that no retry will reuse. A message
     * with no key yet gets one, saved with its body before the request; a save that fails throws, so nothing is sent. A
     * message whose key is saved gets the saved body, and its state moves to `sending` or `unknown` before the request.
     * `null` means the API key differs from the one the first send used, so the provider cannot match this retry.
     *
     * @since 1.5.0
     * @return array{key: string, body: string}|null
     * @throws \RuntimeException When the message cannot be saved before the request.
     */
    public function request(int $connectionId, string $body, string $apiKey): ?array
    {
        if ($this->message === null) {
            return ['key' => wp_generate_uuid4(), 'body' => $body];
        }

        $message = $this->message;
        $key     = $message->idempotency_key;
        $saved   = is_string($key) && $key !== '';

        // A saved request belongs to the connection that first saved it. Another connection may use a new key only when the
        // first request is known not to have been accepted; while its outcome may be held, nothing is sent.
        if ($saved && (int) $message->idempotency_connection_id !== $connectionId) {
            if (ProviderKey::ambiguous($message->idempotency_state)) {
                return null;
            }
            $saved = false;
        }

        if ($saved) {
            $stored = $message->idempotency_request;
            $mac    = $message->idempotency_body_hash;
            if (!is_string($stored) || $stored === '' || !is_string($mac) || !hash_equals($mac, $this->mac($stored, $apiKey))) {
                return null;
            }

            $state = ProviderKey::beforeSend($message->idempotency_state);
            if (!$message->update(['idempotency_state' => $state])) {
                throw new \RuntimeException('The message state could not be saved before the request.');
            }

            return ['key' => $key, 'body' => $stored];
        }

        $key   = wp_generate_uuid4();
        $saved = $message->update([
            'idempotency_key'           => $key,
            'idempotency_connection_id' => $connectionId,
            'idempotency_started_at'    => gmdate('Y-m-d H:i:s'),
            'idempotency_state'         => ProviderKey::SENDING,
            'idempotency_request'       => $body,
            'idempotency_body_hash'     => $this->mac($body, $apiKey),
        ]);
        if (!$saved) {
            throw new \RuntimeException('The idempotency key could not be saved before the request.');
        }

        return ['key' => $key, 'body' => $body];
    }

    /**
     * Record the result of the request {@see request()} allowed: whether the provider may hold the message now.
     *
     * @since 1.5.0
     */
    public function settle(bool $mayHold): void
    {
        if ($this->message === null) {
            return;
        }

        $this->message->update(['idempotency_state' => ProviderKey::afterSend($this->message->idempotency_state, $mayHold)]);
    }

    /**
     * @since 1.5.0
     */
    protected function mac(string $text, string $apiKey): string
    {
        return hash_hmac('sha256', $text, $apiKey);
    }
}
