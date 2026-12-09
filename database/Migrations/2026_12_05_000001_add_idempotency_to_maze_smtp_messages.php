<?php
/**
 * Migration that adds the provider idempotency columns to `maze_smtp_messages`.
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\Migrations\Migration;
use Illuminate\MazeSmtp\Database\Schema\Blueprint;
use Illuminate\MazeSmtp\Support\Facades\Schema;

/**
 * Adds the state a key-based provider needs to make a retry of one message safe. All null for a message that never used
 * a key:
 *
 * - `idempotency_key`: the request key (Elastic Email's `Idempotency-Key`), made once per message.
 * - `idempotency_body_hash`: a keyed hash (HMAC with the API key) of the saved request, so a changed key does not match.
 * - `idempotency_connection_id`: the connection the key was first used on; a message with an ambiguous send stays there.
 * - `idempotency_started_at`: the UTC time the key was first saved, for the key's lifetime.
 * - `idempotency_state`: `sending` or `unknown` while a send may have reached the provider (see `ProviderKey`).
 * - `idempotency_request`: the exact request body, so a retry sends the same bytes. Cleared at each final state.
 *
 * @since 1.5.0
 */
return new class extends Migration
{
    /**
     * @since 1.5.0
     */
    public function up(): void
    {
        Schema::table('maze_smtp_messages', function (Blueprint $table): void {
            $table->string('idempotency_key', 64)->nullable();
            $table->string('idempotency_body_hash', 64)->nullable();
            $table->unsignedBigInteger('idempotency_connection_id')->nullable();
            $table->string('idempotency_started_at', 19)->nullable();
            $table->string('idempotency_state', 16)->nullable();
            $table->longText('idempotency_request')->nullable();
        });
    }

    /**
     * @since 1.5.0
     */
    public function down(): void
    {
        Schema::table('maze_smtp_messages', function (Blueprint $table): void {
            $table->dropColumn('idempotency_key');
            $table->dropColumn('idempotency_body_hash');
            $table->dropColumn('idempotency_connection_id');
            $table->dropColumn('idempotency_started_at');
            $table->dropColumn('idempotency_state');
            $table->dropColumn('idempotency_request');
        });
    }
};
