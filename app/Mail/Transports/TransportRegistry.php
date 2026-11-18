<?php
/**
 * The available transports.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Transports;

defined('ABSPATH') || exit;

/**
 * Maps a connection's `mailer` to the transport that sends it.
 *
 * @since 0.1.0
 */
class TransportRegistry
{
    /** @var array<string, Transport> */
    protected array $transports = [];

    /**
     * @param list<Transport> $transports
     */
    public function __construct(array $transports = [])
    {
        foreach ($transports as $transport) {
            $this->add($transport);
        }
    }

    public function add(Transport $transport): void
    {
        $this->transports[$transport->mailer()] = $transport;
    }

    public function get(string $mailer): ?Transport
    {
        return $this->transports[$mailer] ?? null;
    }

    /**
     * @return list<string>
     */
    public function mailers(): array
    {
        return array_keys($this->transports);
    }
}
