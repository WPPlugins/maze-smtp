<?php
/**
 * PHP mail() transport.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Transports;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Mail\TransportResult;
use MazeSmtp\Models\Connection;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Sends through PHP's `mail()` function, the way WordPress does by default. The server's mail setup decides what
 * happens next, so "delivered" means only that `mail()` accepted the message.
 *
 * @since 0.1.0
 */
class PhpMailTransport implements Transport
{
    public function mailer(): string
    {
        return 'php';
    }

    public function problem(Connection $connection): ?string
    {
        return null;
    }

    public function normalize(array $input, array $current): array
    {
        return ['settings' => [], 'errors' => []];
    }

    public function publicSettings(Connection $connection): array
    {
        return [];
    }

    public function configure(PHPMailer $mailer, Connection $connection): void
    {
        $mailer->isMail();
    }

    public function send(PHPMailer $mailer, Connection $connection): TransportResult
    {
        $this->configure($mailer, $connection);

        try {
            // A mailer that does not throw reports a refused hand-off by returning false: that is a failure too.
            if ($mailer->send() !== true) {
                $reason = trim((string) $mailer->ErrorInfo);

                throw new PHPMailerException($reason !== '' ? $reason : __('mail() did not accept the message.', 'maze-smtp')); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text, shown as text, not HTML.
            }
        } catch (PHPMailerException $e) {
            // Recipients, attachments and the body are checked before any transport runs, so what is left is the
            // mail function itself (no sendmail binary, a refused hand-off, a disabled function).
            return TransportResult::failed(
                FailureClass::Connection,
                $e->getMessage(),
                '',
                'mail() refused the message. Check the server\'s sendmail_path or use an SMTP or Mailgun connection.'
            );
        }

        return TransportResult::delivered('mail() accepted the message.', $mailer->getLastMessageID() ?: null);
    }
}
