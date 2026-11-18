<?php
/**
 * The sender rules of a connection.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

use MazeSmtp\Models\Connection;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Applies a connection's sender to a built message, after `phpmailer_init` and before the transport.
 *
 * Each connection has one sender address (OD-23) and three rules:
 *
 * - **Force From email** (on by default): the message is sent as the connection's address. The From a plugin
 *   asked for becomes the Reply-To, unless the message already has one, so replies still reach it. Off, the
 *   plugin's From is kept (the server must accept it); WordPress's own `wordpress@` default is still replaced,
 *   because nobody chose it.
 * - **Force From name** (off by default): the connection's name replaces the plugin's. Off, a plugin's name is
 *   kept and only WordPress's default "WordPress" is replaced.
 * - **Return-Path** (on by default): the envelope sender, where bounces go, is set to the From address. Off, it is
 *   left to the server and to other plugins.
 *
 * PHP mail with WordPress's defaults (no connection) has no sender and changes nothing.
 *
 * @since 0.1.0
 */
class SenderIdentity
{
    /**
     * @since 0.1.0
     */
    public function apply(PHPMailer $mailer, Connection $connection): void
    {
        $sender = strtolower(trim((string) $connection->from_email));
        if ($sender === '') {
            return;
        }

        $original     = (string) $mailer->From;
        $originalName = (string) $mailer->FromName;
        $isDefault    = $original === '' || str_starts_with(strtolower($original), 'wordpress@');
        $senderName   = (string) $connection->from_name;

        $name = $originalName;
        if ($senderName !== '' && ($connection->force_from_name || $originalName === '' || $originalName === 'WordPress')) {
            $name = $senderName;
        }

        if (strcasecmp($original, $sender) !== 0 && ($connection->force_from_email || $isDefault)) {
            $mailer->setFrom($sender, $name, false);

            if (!$isDefault && $mailer->getReplyToAddresses() === []) {
                try {
                    $mailer->addReplyTo($original, $originalName === 'WordPress' ? '' : $originalName);
                } catch (\Throwable) {
                    // An unusable original From simply gets no Reply-To.
                }
            }
        } else {
            $mailer->FromName = $name;
        }

        if ($connection->return_path) {
            $mailer->Sender = (string) $mailer->From;
        }
    }
}
