<?php
/**
 * The transport contract.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Transports;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\TransportResult;
use MazeSmtp\Models\Connection;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Sends a fully built PHPMailer message through one kind of connection.
 *
 * @since 0.1.0
 */
interface Transport
{
    /**
     * The `mailer` value of connections this transport serves (`php`, `smtp`, `mailgun`).
     *
     * @since 0.1.0
     */
    public function mailer(): string;

    /**
     * What stops the connection from sending (a missing setting, an unreadable password), or `null` when it is
     * complete.
     *
     * @since 0.1.0
     */
    public function problem(Connection $connection): ?string;

    /**
     * Validate and clean the mailer settings sent by the admin. Secrets left empty keep their stored value.
     *
     * @since 0.1.0
     * @param array<string, mixed> $input   The `settings` object of the request.
     * @param array<string, mixed> $current The connection's stored settings (empty for a new connection).
     * @return array{settings: array<string, mixed>, errors: array<string, list<string>>} Errors keyed `settings.<field>`.
     */
    public function normalize(array $input, array $current): array;

    /**
     * The settings safe to show in the admin: never a secret, only whether one is stored.
     *
     * @since 0.1.0
     * @return array<string, mixed>
     */
    public function publicSettings(Connection $connection): array;

    /**
     * Point the mailer at this transport without sending (used by simulation to build the exact headers).
     *
     * @since 0.1.0
     */
    public function configure(PHPMailer $mailer, Connection $connection): void;

    /**
     * Send the message. Never throws: every failure comes back as a classified result.
     *
     * @since 0.1.0
     */
    public function send(PHPMailer $mailer, Connection $connection): TransportResult;
}
