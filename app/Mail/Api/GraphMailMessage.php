<?php
/**
 * One message, as Microsoft Graph's `sendMail` needs it: the JSON fields, the raw MIME and whether it has attachments.
 *
 * @package MazeSmtp
 * @since   1.3.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Api;

defined('ABSPATH') || exit;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * Built from a PHPMailer that has already run `preSend()`, so its MIME form exists. A message is sent as MIME when the JSON
 * form cannot carry it: attachments (BooleanSMTP's rule, plan 004 choice 7), and a plain-text alternative or custom headers,
 * which the JSON `message` object has no field for.
 *
 * @since 1.3.0
 */
final class GraphMailMessage
{
    /**
     * @param list<array{address: string, name: string}> $to
     * @param list<array{address: string, name: string}> $cc
     * @param list<array{address: string, name: string}> $bcc
     * @param list<array{address: string, name: string}> $replyTo
     * @param array{address: string, name: string}|null  $from
     */
    public function __construct(
        public readonly string $subject,
        public readonly string $body,
        public readonly string $contentType,
        public readonly array $to,
        public readonly array $cc,
        public readonly array $bcc,
        public readonly array $replyTo,
        public readonly ?array $from,
        public readonly string $mime,
        public readonly bool $hasAttachments,
        public readonly bool $needsMime = false,
    ) {
    }

    /**
     * @since 1.3.0
     */
    public static function fromPhpMailer(PHPMailer $mailer): self
    {
        $mime        = (string) $mailer->getSentMIMEMessage();
        $attachments = $mailer->getAttachments();
        $from        = trim((string) $mailer->From);
        $fromName    = trim((string) $mailer->FromName);

        return new self(
            subject: (string) $mailer->Subject,
            body: (string) $mailer->Body,
            contentType: strtolower((string) $mailer->ContentType) === 'text/plain' ? 'Text' : 'HTML',
            to: self::recipients($mailer->getToAddresses()),
            cc: self::recipients($mailer->getCcAddresses()),
            bcc: self::recipients($mailer->getBccAddresses()),
            replyTo: self::recipients($mailer->getReplyToAddresses()),
            from: $from === '' ? null : ['address' => $from, 'name' => $fromName],
            mime: $mime,
            hasAttachments: is_array($attachments) && $attachments !== [],
            needsMime: (string) $mailer->AltBody !== '' || $mailer->getCustomHeaders() !== [],
        );
    }

    /**
     * The JSON `message` object of `sendMail`.
     *
     * @since 1.3.0
     * @return array<string, mixed>
     */
    public function toGraphJson(): array
    {
        $payload = [
            'subject' => $this->subject,
            'body'    => ['contentType' => $this->contentType, 'content' => $this->body],
        ];

        if ($this->to !== []) {
            $payload['toRecipients'] = self::graphRecipients($this->to);
        }
        if ($this->cc !== []) {
            $payload['ccRecipients'] = self::graphRecipients($this->cc);
        }
        if ($this->bcc !== []) {
            $payload['bccRecipients'] = self::graphRecipients($this->bcc);
        }
        if ($this->replyTo !== []) {
            $payload['replyTo'] = self::graphRecipients($this->replyTo);
        }
        if ($this->from !== null) {
            $address = ['address' => $this->from['address']];
            if ($this->from['name'] !== '') {
                $address['name'] = $this->from['name'];
            }
            $payload['from'] = ['emailAddress' => $address];
        }

        return $payload;
    }

    /**
     * PHPMailer lists recipients as `[email, name]` pairs, or as `email => name` pairs. Both are read.
     *
     * @param array<array-key, mixed> $rows
     * @return list<array{address: string, name: string}>
     */
    private static function recipients(array $rows): array
    {
        $out = [];
        foreach ($rows as $key => $value) {
            if (is_array($value)) {
                $address = trim((string) ($value[0] ?? ''));
                $name    = trim((string) ($value[1] ?? ''));
            } else {
                $address = trim(is_string($key) ? $key : '');
                $name    = is_string($value) ? trim($value) : '';
            }

            if ($address !== '') {
                $out[] = ['address' => $address, 'name' => $name];
            }
        }

        return $out;
    }

    /**
     * @param list<array{address: string, name: string}> $rows
     * @return list<array{emailAddress: array{address: string, name?: string}}>
     */
    private static function graphRecipients(array $rows): array
    {
        return array_map(static function (array $row): array {
            $address = ['address' => $row['address']];
            if ($row['name'] !== '') {
                $address['name'] = $row['name'];
            }

            return ['emailAddress' => $address];
        }, $rows);
    }
}
