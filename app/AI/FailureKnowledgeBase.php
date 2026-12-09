<?php
/**
 * The explain-failure knowledge base.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\AI;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\FailureClass;

/**
 * One deterministic entry per failure class: what it means, why it usually happens, what to do next. No LLM and no
 * network — the same failure is explained the same way every time. Exhaustive by design: a new FailureClass case
 * without a row here fails the knowledge-base test.
 *
 * @since 1.0.0
 */
final class FailureKnowledgeBase
{
    /**
     * The entry for one failure class.
     *
     * @since 1.0.0
     * @return array{meaning: string, causes: list<string>, next_steps: list<string>}
     */
    public static function entry(FailureClass $class): array
    {
        return match ($class) {
            FailureClass::Auth => [
                'meaning'    => __('The sending connection\'s credentials were refused.', 'maze-smtp'),
                'causes'     => [
                    __('The password or API key is wrong, or was rotated at the provider.', 'maze-smtp'),
                    __('The key was revoked or has expired.', 'maze-smtp'),
                    __('The provider requires an application password or 2FA login.', 'maze-smtp'),
                ],
                'next_steps' => [
                    __('Re-enter the credentials in the connection and save.', 'maze-smtp'),
                    __('Rotate the key in the provider dashboard, then update it here.', 'maze-smtp'),
                    __('Send a test email to confirm the connection works again.', 'maze-smtp'),
                ],
            ],
            FailureClass::Connection => [
                'meaning'    => __('The mail server could not be reached: no connection, a TLS failure or a timeout.', 'maze-smtp'),
                'causes'     => [
                    __('The host or port is wrong, or encryption is misconfigured.', 'maze-smtp'),
                    __('The web server blocks outbound mail ports (25, 465, 587).', 'maze-smtp'),
                    __('The provider had a brief network or TLS problem.', 'maze-smtp'),
                ],
                'next_steps' => [
                    __('Check the host, port and encryption settings of the connection.', 'maze-smtp'),
                    __('Ask the host whether outbound mail ports are open.', 'maze-smtp'),
                    __('Send a test through another connection to isolate the problem.', 'maze-smtp'),
                ],
            ],
            FailureClass::RateLimited => [
                'meaning'    => __('The provider asked to slow down; this is a limit, not a fault.', 'maze-smtp'),
                'causes'     => [
                    __('The plan\'s sending or rate limit was hit.', 'maze-smtp'),
                    __('Too many messages or recipients in a short window.', 'maze-smtp'),
                ],
                'next_steps' => [
                    __('Wait for the window to pass; retries usually succeed.', 'maze-smtp'),
                    __('Spread sends over time or lower the sending rate.', 'maze-smtp'),
                    __('Raise the plan limits at the provider if this recurs.', 'maze-smtp'),
                ],
            ],
            FailureClass::Server => [
                'meaning'    => __('The server or provider had a temporary problem and refused the message for now.', 'maze-smtp'),
                'causes'     => [
                    __('A provider incident or maintenance (SMTP 4xx, HTTP 5xx).', 'maze-smtp'),
                    __('Greylisting: the first attempt from a new sender is deferred.', 'maze-smtp'),
                ],
                'next_steps' => [
                    __('Retry later; the automatic retries often deliver these.', 'maze-smtp'),
                    __('Check the provider status page.', 'maze-smtp'),
                ],
            ],
            FailureClass::Config => [
                'meaning'    => __('The connection is disabled, incomplete or missing.', 'maze-smtp'),
                'causes'     => [
                    __('The connection was switched off.', 'maze-smtp'),
                    __('A required setting is empty or invalid.', 'maze-smtp'),
                    __('The connection was deleted while messages were still queued.', 'maze-smtp'),
                ],
                'next_steps' => [
                    __('Complete and enable the connection.', 'maze-smtp'),
                    __('Set a default and a fallback connection.', 'maze-smtp'),
                ],
            ],
            FailureClass::RecipientRejected => [
                'meaning'    => __('Every recipient was refused, or no valid recipient was given. Another try will not help.', 'maze-smtp'),
                'causes'     => [
                    __('The address is misspelled or does not exist.', 'maze-smtp'),
                    __('The mailbox was not found or no longer accepts mail.', 'maze-smtp'),
                    __('The form or list sent an empty recipient field.', 'maze-smtp'),
                ],
                'next_steps' => [
                    __('Verify the address is correct.', 'maze-smtp'),
                    __('Remove invalid recipients from the list or form.', 'maze-smtp'),
                ],
            ],
            FailureClass::ContentRejected => [
                'meaning'    => __('The message itself was refused: its size, content or policy. Another try will not help.', 'maze-smtp'),
                'causes'     => [
                    __('The message or its attachments are too large.', 'maze-smtp'),
                    __('The content tripped a spam or policy filter.', 'maze-smtp'),
                    __('The sender is not allowed to send as this address (SPF/DKIM alignment).', 'maze-smtp'),
                ],
                'next_steps' => [
                    __('Reduce the message size and attachments.', 'maze-smtp'),
                    __('Review links and wording that filters may flag.', 'maze-smtp'),
                    __('Check the domain\'s SPF, DKIM and DMARC records.', 'maze-smtp'),
                ],
            ],
            FailureClass::AttachmentMissing => [
                'meaning'    => __('An attachment could not be read. Another try will not help.', 'maze-smtp'),
                'causes'     => [
                    __('The file was deleted or moved before the message was sent.', 'maze-smtp'),
                    __('The file is not readable by the web server.', 'maze-smtp'),
                ],
                'next_steps' => [
                    __('Check the file still exists at the path the sender used.', 'maze-smtp'),
                    __('Re-attach the file and send again.', 'maze-smtp'),
                ],
            ],
            FailureClass::OutcomeUnknown => [
                'meaning'    => __('The provider may already have accepted the message before the request failed. Sending it again will not help and could deliver it twice.', 'maze-smtp'),
                'causes'     => [
                    __('The provider was slow, and the connection gave up waiting for its answer.', 'maze-smtp'),
                    __('The connection broke after the request had been sent.', 'maze-smtp'),
                ],
                'next_steps' => [
                    __('Check the provider\'s sending log for this message before sending it again.', 'maze-smtp'),
                    __('If the provider shows no such message, send it again yourself.', 'maze-smtp'),
                ],
            ],
            FailureClass::Unknown => [
                'meaning'    => __('The failure was not recognised; it is treated as temporary.', 'maze-smtp'),
                'causes'     => [
                    __('The provider returned a new or changed error format.', 'maze-smtp'),
                    __('The error text was empty or truncated.', 'maze-smtp'),
                ],
                'next_steps' => [
                    __('Read the raw error on the message in the email log.', 'maze-smtp'),
                    __('Retry once; if it keeps failing, report the error text.', 'maze-smtp'),
                ],
            ],
        };
    }
}
