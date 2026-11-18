<?php
/**
 * Migration that creates the messages table.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\Migrations\Migration;
use Illuminate\MazeSmtp\Database\Schema\Blueprint;
use Illuminate\MazeSmtp\Support\Facades\Schema;

/**
 * Creates `maze_smtp_messages`: one row per `wp_mail()` call, moved through its states by the delivery lifecycle.
 * `payload` holds the original call while a retry may still need it and is cleared once the message is final.
 * `attempt_log` stores the bounded delivery history for this message without another table.
 *
 * @since 0.1.0
 */
return new class extends Migration
{
    protected string $tableName = 'maze_smtp_messages';

    protected string $action = 'create';

    protected string $plugin = 'maze-smtp';

    protected string $version = '0.1.0';

    /** @var array<string, string> */
    protected array $columns = [
        'id'                  => 'bigint',
        'status'              => 'varchar',
        'connection_id'       => 'bigint',
        'subject'             => 'text',
        'from_email'          => 'varchar',
        'from_name'           => 'varchar',
        'to_list'             => 'text',
        'recipients'          => 'longtext',
        'content_type'        => 'varchar',
        'headers'             => 'longtext',
        'body'                => 'longtext',
        'alt_body'            => 'longtext',
        'attachments'         => 'text',
        'source'              => 'varchar',
        'attempt_count'       => 'tinyint',
        'retry_count'         => 'tinyint',
        'attempt_log'         => 'longtext',
        'next_attempt_at'     => 'datetime',
        'claimed_at'          => 'datetime',
        'error_class'         => 'varchar',
        'last_error'          => 'text',
        'provider_message_id' => 'varchar',
        'payload'             => 'longtext',
        'sent_at'             => 'datetime',
        'created_at'          => 'timestamp',
        'updated_at'          => 'timestamp',
    ];

    /**
     * Create the table.
     *
     * @since 0.1.0
     */
    public function up(): void
    {
        Schema::create('maze_smtp_messages', function (Blueprint $table) {
            $table->id();
            $table->string('status', 20)->index();
            $table->unsignedBigInteger('connection_id')->nullable()->index();
            $table->text('subject')->nullable();
            $table->string('from_email', 191)->nullable();
            $table->string('from_name', 191)->nullable();
            $table->text('to_list')->nullable();
            $table->longText('recipients')->nullable();
            $table->string('content_type', 100)->nullable();
            $table->longText('headers')->nullable();
            $table->longText('body')->nullable();
            $table->longText('alt_body')->nullable();
            $table->text('attachments')->nullable();
            $table->string('source', 191)->nullable();
            $table->unsignedTinyInteger('attempt_count')->default(0);
            $table->unsignedTinyInteger('retry_count')->default(0);
            $table->longText('attempt_log')->nullable();
            $table->datetime('next_attempt_at')->nullable()->index();
            $table->datetime('claimed_at')->nullable();
            $table->string('error_class', 40)->nullable();
            $table->text('last_error')->nullable();
            $table->string('provider_message_id', 255)->nullable();
            $table->longText('payload')->nullable();
            $table->datetime('sent_at')->nullable();
            $table->timestamp('created_at')->nullable()->index();
            $table->timestamp('updated_at')->nullable();
        });
    }

    /**
     * Drop the table.
     *
     * @since 0.1.0
     */
    public function down(): void
    {
        Schema::dropIfExists('maze_smtp_messages');
    }
};
