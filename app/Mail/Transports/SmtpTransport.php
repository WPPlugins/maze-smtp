<?php
/**
 * SMTP transport.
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
use MazeSmtp\Support\Secrets;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Sends through any SMTP server with PHPMailer's own client.
 *
 * Settings: `host`, `port`, `encryption` (`none`, `tls` for STARTTLS, `ssl` for implicit TLS), `auth`, `username`
 * and `password` (encrypted with {@see Secrets}). The `MAZE_SMTP_SMTP_PASSWORD` constant, when `wp-config.php`
 * defines it, is the password of every SMTP connection and nothing is stored. Every attempt keeps the SMTP conversation as its delivery details,
 * with credentials and the message content left out.
 *
 * A server preset (`preset`, with `preset_region` when the preset offers regions) is a choice from the Server list: Amazon
 * SES, or a server a plugin added with the `maze_smtp_server_presets` filter. The preset fills `host` and the port, and
 * limits the encryption and authentication it accepts. The host, port, encryption and credentials are stored in the
 * connection, so the connection keeps sending if its preset is removed later. The IAM access key of the SES API connection
 * is never used here.
 *
 * @since 0.1.0
 */
class SmtpTransport implements Transport
{
    /** Seconds to wait for the server at each step. */
    public const TIMEOUT = 15;

    public const ENCRYPTIONS = ['none', 'tls', 'ssl'];

    /** @var list<string> The conversation of the current attempt. */
    protected array $transcript = [];

    /** @var array{command: string, reply: string}|null The last command the server refused. */
    protected ?array $refused = null;

    /** Whether the client is streaming the message content (between `354` and the server's next reply). */
    protected bool $inData = false;

    public function __construct(protected Secrets $secrets, protected SmtpPresets $presets)
    {
    }

    public function mailer(): string
    {
        return 'smtp';
    }

    public function problem(Connection $connection): ?string
    {
        if ((string) $connection->setting('host', '') === '' || (int) $connection->setting('port', 0) <= 0) {
            return __('The SMTP host and port are missing.', 'maze-smtp');
        }

        if ($connection->setting('auth', true)) {
            if ((string) $connection->setting('username', '') === '') {
                return __('The SMTP username is missing.', 'maze-smtp');
            }
            if ($this->password($connection) === null) {
                return __('The SMTP password is missing or can no longer be read (the site\'s security keys changed). Enter it again.', 'maze-smtp');
            }
        }

        return null;
    }

    public function normalize(array $input, array $current): array
    {
        $errors     = [];
        $host       = strtolower(trim(sanitize_text_field((string) ($input['host'] ?? ''))));
        $host       = (string) preg_replace('#^[a-z]+://#', '', $host);
        $encryption = (string) ($input['encryption'] ?? 'tls');
        $port       = (int) ($input['port'] ?? 0);
        $auth       = filter_var($input['auth'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $username   = trim(sanitize_text_field((string) ($input['username'] ?? '')));
        $password   = (string) ($input['password'] ?? '');

        // A server preset fills the endpoint, so the host field is not the one that counts. A preset the server list no
        // longer offers is refused, and the connection keeps its stored host until someone chooses again.
        $presetId     = trim((string) ($input['preset'] ?? ''));
        $presetRegion = trim((string) ($input['preset_region'] ?? ''));
        $preset       = null;
        if ($presetId !== '' && $presetId !== SmtpPresets::CUSTOM) {
            $preset = $this->presets->find($presetId);
            if ($preset === null) {
                $errors['settings.preset'][] = __('That server is not available. Choose another server.', 'maze-smtp');
            }
        }

        if ($preset !== null) {
            if ($preset['host_pattern'] === null) {
                $host = (string) $preset['host'];
            } else {
                $presetHost = $this->presets->hostFor($preset, $presetRegion);
                if ($presetHost === null) {
                    $errors['settings.preset_region'][] = __('Choose a region from the list.', 'maze-smtp');
                } else {
                    $host = $presetHost;
                }
            }
        }

        if ($host === '' || !preg_match(SmtpPresets::HOST_PATTERN, $host)) {
            $errors['settings.host'][] = __('Enter the server name, for example smtp.example.com.', 'maze-smtp');
        }

        if (!in_array($encryption, self::ENCRYPTIONS, true)) {
            $errors['settings.encryption'][] = __('Choose None, STARTTLS or SSL/TLS.', 'maze-smtp');
        } elseif ($preset !== null && !in_array($encryption, $preset['encryptions'], true)) {
            $errors['settings.encryption'][] = __('This server does not accept that encryption. Choose one of the options offered.', 'maze-smtp');
        }

        if ($port === 0) {
            // The usual port of the encryption, as the form shows it: 465 for SSL/TLS, 25 for none, 587 for STARTTLS.
            $port = $preset['port'] ?? match ($encryption) {
                'ssl'   => 465,
                'none'  => 25,
                default => 587,
            };
        }
        if ($port < 1 || $port > 65535) {
            $errors['settings.port'][] = __('Enter a port between 1 and 65535.', 'maze-smtp');
        }

        $stored = null;
        if ($auth) {
            if ($username === '') {
                $errors['settings.username'][] = __('Enter the username the server expects (often the full email address).', 'maze-smtp');
            }

            // An empty password keeps the stored one, so the form never needs to show it.
            if ($this->secrets->constant('SMTP_PASSWORD') !== null) {
                $stored = null;
            } elseif ($password !== '') {
                if ($this->secrets->canEncrypt()) {
                    $stored = $this->secrets->encrypt($password);
                } else {
                    $errors['settings.password'][] = __('Set a random MAZE_SMTP_SECRET_KEY (at least 32 characters) or unique WordPress keys and salts in wp-config.php before saving credentials.', 'maze-smtp');
                }
            } elseif (is_string($current['password'] ?? null) && $current['password'] !== '') {
                $stored = $current['password'];
            } else {
                $errors['settings.password'][] = __('Enter the password.', 'maze-smtp');
            }
        }

        if ($preset !== null && $preset['auth_required'] && !$auth) {
            $errors['settings.auth'][] = __('This server needs the SMTP username and password.', 'maze-smtp');
        }

        $settings = [
            'host'       => $host,
            'port'       => $port,
            'encryption' => $encryption,
            'auth'       => $auth,
            'username'   => $auth ? $username : '',
            'password'   => $stored,
        ];
        if ($preset !== null) {
            $settings['preset'] = $preset['id'];
            if ($preset['host_pattern'] !== null) {
                $settings['preset_region'] = $presetRegion;
            }
        }

        return [
            'settings' => $settings,
            'errors'   => $errors,
        ];
    }

    public function publicSettings(Connection $connection): array
    {
        return [
            'host'         => (string) $connection->setting('host', ''),
            'port'         => (int) $connection->setting('port', 587),
            'encryption'   => (string) $connection->setting('encryption', 'tls'),
            'auth'         => (bool) $connection->setting('auth', true),
            'username'     => (string) $connection->setting('username', ''),
            'has_password' => is_string($connection->setting('password')) && $connection->setting('password') !== '',
            'password_constant' => $this->secrets->constant('SMTP_PASSWORD') !== null,
            'preset'        => (string) $connection->setting('preset', ''),
            'preset_region' => (string) $connection->setting('preset_region', ''),
        ];
    }

    public function configure(PHPMailer $mailer, Connection $connection): void
    {
        $encryption = (string) $connection->setting('encryption', 'tls');
        $auth       = (bool) $connection->setting('auth', true);

        $mailer->isSMTP();
        $mailer->Host          = (string) $connection->setting('host', '');
        $mailer->Port          = (int) $connection->setting('port', 587);
        $mailer->SMTPSecure    = $encryption === 'none' ? '' : $encryption;
        // "None" means none: PHPMailer would otherwise switch on STARTTLS whenever the server offers it.
        $mailer->SMTPAutoTLS   = $encryption !== 'none';
        $mailer->SMTPAuth      = $auth;
        $mailer->Username      = $auth ? (string) $connection->setting('username', '') : '';
        $mailer->Password      = '';
        $mailer->Timeout       = self::TIMEOUT;
        $mailer->SMTPKeepAlive = false;
    }

    public function send(PHPMailer $mailer, Connection $connection): TransportResult
    {
        $this->configure($mailer, $connection);
        $mailer->Password = (string) $this->password($connection);

        $this->transcript = [];
        $this->refused    = null;
        $this->inData     = false;
        $accepted = null;

        // PHPMailer reuses an open socket whatever host it leads to: start from a fresh connection.
        $mailer->smtpClose();
        $mailer->SMTPDebug   = 3;
        $mailer->Debugoutput = function (string $line) use (&$accepted): void {
            $decision = $this->listen($line);
            if ($decision !== null) {
                $accepted = $decision;
            }
        };

        try {
            // A mailer that does not throw reports a refused send by returning false: it is handled as the exception it is.
            if ($mailer->send() !== true) {
                $reason = trim((string) $mailer->ErrorInfo);

                throw new PHPMailerException($reason !== '' ? $reason : __('The server did not accept the message.', 'maze-smtp')); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text, shown as text, not HTML.
            }
            $result = TransportResult::delivered($this->details(), $this->queueId() ?? ($mailer->getLastMessageID() ?: null));
        } catch (PHPMailerException $e) {
            if ($accepted === true) {
                // The server took the message for the recipients it accepted; a retry would send it to them twice.
                $result = TransportResult::delivered(
                    $this->details() . "\n" . 'Some recipients were refused: ' . trim($e->getMessage()),
                    $this->queueId() ?? ($mailer->getLastMessageID() ?: null)
                );
            } else {
                [$failure, $code] = $this->classify($e->getMessage());
                $result = TransportResult::failed($failure, $this->explain($e->getMessage()), $code, $this->details());
            }
        } finally {
            // PHPMailer leaves the socket open after a refused MAIL FROM or DATA; the next attempt may go to another
            // server. The global mailer outlives this attempt: leave no connection, credential or debug hook on it.
            $mailer->smtpClose();
            $mailer->Password    = '';
            $mailer->SMTPDebug   = 0;
            $mailer->Debugoutput = 'echo';
        }

        return $result;
    }

    /**
     * Collect one debug line: credentials are already hidden by PHPMailer below level 4; the message content
     * between `DATA` and the final `.` is replaced by one line.
     */
    protected function listen(string $line): ?bool
    {
        $line = rtrim($line);
        if ($line === '') {
            return null;
        }

        if (str_starts_with($line, 'SERVER -> CLIENT: 354')) {
            $this->inData       = true;
            $this->transcript[] = $line;
            $this->transcript[] = 'CLIENT -> SERVER: [message content not logged]';

            return null;
        }

        $accepted = null;
        if ($this->inData) {
            if (str_starts_with($line, 'SERVER -> CLIENT:') || str_starts_with($line, 'SMTP ERROR:')) {
                $this->inData   = false;
                $accepted       = str_starts_with($line, 'SERVER -> CLIENT: 250');
            } else {
                return null;
            }
        }

        // The last refusal decides the class (an EHLO refused before a working HELO is superseded).
        if (preg_match('/^SMTP ERROR: (.+?) command failed: (.*)$/s', $line, $m) && !in_array(strtoupper($m[1]), ['QUIT', 'RSET'], true)) {
            $this->refused = ['command' => strtoupper($m[1]), 'reply' => trim($m[2])];
        }

        // Defence in depth: an AUTH PLAIN token on the same line as the command.
        $line = (string) preg_replace('/^(CLIENT -> SERVER: AUTH \S+) \S+$/', '$1 [credentials hidden]', $line);

        if (count($this->transcript) < 200) {
            $this->transcript[] = $line;
        }

        return $accepted;
    }

    protected function details(): string
    {
        return implode("\n", $this->transcript);
    }

    /**
     * The queue id many servers return after `DATA` ("250 2.0.0 Ok: queued as 4Xyz").
     */
    protected function queueId(): ?string
    {
        foreach (array_reverse($this->transcript) as $line) {
            if (preg_match('/^SERVER -> CLIENT: 250[ -].*?(?:queued as|id=)\s*([A-Za-z0-9._@<>-]{4,})/i', $line, $m)) {
                return trim($m[1], '<>');
            }
        }

        return null;
    }

    /**
     * Map the refused command and the server's reply code to a failure class.
     *
     * @return array{0: FailureClass, 1: string} The class and the SMTP reply code (empty when none).
     */
    protected function classify(string $error): array
    {
        if ($this->refused === null) {
            if (stripos($error, 'authenticate') !== false) {
                return [FailureClass::Auth, ''];
            }

            // Once the body has started (the server answered 354), a lost connection leaves the server's final answer
            // unknown: the message may already be queued, so it is not retried. Before that, nothing was accepted.
            return [$this->inData ? FailureClass::OutcomeUnknown : FailureClass::Connection, ''];
        }

        $command = $this->refused['command'];
        $reply   = $this->refused['reply'];
        $code    = preg_match('/^(\d{3})/', $reply, $m) ? $m[1] : '';
        $first   = $code[0] ?? '';

        $failure = match (true) {
            $command === 'AUTH' || in_array($code, ['530', '534', '535', '538'], true)
                || in_array($command, ['USERNAME', 'PASSWORD', 'USER & PASSWORD'], true) => FailureClass::Auth,
            $command === 'STARTTLS', $command === 'EHLO', $command === 'HELO'        => FailureClass::Connection,
            $code === '421', $code === '452', (bool) preg_match('/rate|too many|throttl|limit/i', $reply) => FailureClass::RateLimited,
            $first === '4'                                                            => FailureClass::Server,
            $command === 'MAIL FROM'                                                  => FailureClass::Config,
            $command === 'RCPT TO' && (bool) preg_match('/relay|not permitted|authenticat/i', $reply) => FailureClass::Config,
            $command === 'RCPT TO'                                                    => FailureClass::RecipientRejected,
            str_starts_with($command, 'DATA') || $code === '552' || $code === '554'   => FailureClass::ContentRejected,
            default                                                                   => FailureClass::Unknown,
        };

        return [$failure, $code];
    }

    /**
     * The error to log: PHPMailer's message plus the server's own words.
     */
    protected function explain(string $error): string
    {
        $error = trim($error);
        if ($this->refused === null || str_contains($error, $this->refused['reply'])) {
            return $error;
        }

        return sprintf('%s (%s: %s)', $error, $this->refused['command'], $this->refused['reply']);
    }

    protected function password(Connection $connection): ?string
    {
        $constant = $this->secrets->constant('SMTP_PASSWORD');
        if ($constant !== null) {
            return $constant;
        }

        $plain = $this->secrets->decrypt(is_string($connection->setting('password')) ? $connection->setting('password') : null);

        return $plain === null || $plain === '' ? null : $plain;
    }
}
