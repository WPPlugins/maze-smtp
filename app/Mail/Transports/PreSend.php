<?php
/**
 * Prepares a PHPMailer message for a transport that posts its MIME form.
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Transports;

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

defined('ABSPATH') || exit;

/**
 * `preSend()` builds the MIME form. A mailer with exceptions off reports a failed build by returning false and keeps the
 * MIME of the previous message, so the result is checked here: a failed build must never reach a provider.
 *
 * @since 1.5.0
 */
final class PreSend
{
    /**
     * @throws PHPMailerException When the message cannot be prepared.
     */
    public static function run(PHPMailer $mailer): void
    {
        if ($mailer->preSend() !== true) {
            $reason = trim((string) $mailer->ErrorInfo);

            throw new PHPMailerException($reason !== '' ? $reason : __('The message could not be prepared, so nothing was sent.', 'maze-smtp')); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text, shown as text, not HTML.
        }
    }
}
