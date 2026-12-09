<?php
/**
 * The connections a message can use.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\Transports\TransportRegistry;
use MazeSmtp\Models\Connection;
use MazeSmtp\Repositories\ConnectionRepository;
use MazeSmtp\Support\Settings;

/**
 * Every configured connection, cached for the request, and whether each can send.
 *
 * A connection is **available** when it is enabled and complete (its transport reports no problem). Routing
 * ({@see Routing\Router}) only ever picks available connections, except a test that names one on purpose.
 *
 * @since 0.1.0
 */
class Connections
{
    /** @var list<Connection>|null */
    protected ?array $connections = null;

    /** The site the cached list belongs to: a request that switches sites must not send with the previous site's list. */
    protected ?int $cachedBlogId = null;

    public function __construct(
        protected TransportRegistry $transports,
        protected Settings $settings,
        protected ConnectionRepository $repository,
    ) {
    }

    /**
     * The default connection when it is available, else the first available one, else PHP mail with WordPress's
     * own sender.
     *
     * @since 0.1.0
     */
    public function primary(): Connection
    {
        $default = $this->find($this->settings->int('default_connection_id'));
        if ($default !== null && $this->isAvailable($default)) {
            return $default;
        }

        return $this->available()[0] ?? $this->phpDefault();
    }

    /**
     * The configured fallback connection when it is available, else `null`.
     *
     * @since 0.1.0
     */
    public function fallback(): ?Connection
    {
        $fallback = $this->find($this->settings->int('fallback_connection_id'));

        return $fallback !== null && $this->isAvailable($fallback) ? $fallback : null;
    }

    /**
     * The available connection whose sender is this address (case-insensitive), or `null`. Senders are unique, so
     * there is at most one.
     *
     * @since 0.1.0
     */
    public function bySender(string $email): ?Connection
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return null;
        }

        foreach ($this->available() as $connection) {
            if (strtolower(trim((string) $connection->from_email)) === $email) {
                return $connection;
            }
        }

        return null;
    }

    /**
     * Whether a connection can be used now.
     *
     * @since 0.1.0
     */
    public function isAvailable(Connection $connection): bool
    {
        return $connection->enabled && $this->problem($connection) === null;
    }

    /**
     * Why a connection cannot send (unknown mailer, missing setting), or `null` when it is complete.
     *
     * @since 0.1.0
     */
    public function problem(Connection $connection): ?string
    {
        $transport = $this->transports->get((string) $connection->mailer);
        if ($transport === null) {
            /* translators: %s: mailer key. */
            return sprintf(__('MazeSMTP cannot send "%s" connections.', 'maze-smtp'), (string) $connection->mailer);
        }

        return $transport->problem($connection);
    }

    /**
     * PHP mail with WordPress's own sender: used only while no connection is available. It has no id, no sender
     * and no sender rules, so the message goes out exactly as WordPress built it.
     *
     * @since 0.1.0
     */
    public function phpDefault(): Connection
    {
        $connection = new Connection();
        $connection->name             = 'PHP mail (WordPress default)';
        $connection->mailer           = 'php';
        $connection->from_email       = '';
        $connection->from_name        = '';
        $connection->settings         = [];
        $connection->enabled          = true;
        $connection->force_from_email = false;
        $connection->force_from_name  = false;
        $connection->return_path      = false;

        return $connection;
    }

    /**
     * @since 0.1.0
     */
    public function find(int $id): ?Connection
    {
        if ($id <= 0) {
            return null;
        }

        foreach ($this->all() as $connection) {
            if ($connection->id === $id) {
                return $connection;
            }
        }

        return null;
    }

    /**
     * Every connection, oldest first; cached for the request and for the site it was read from.
     *
     * @since 0.1.0
     * @return list<Connection>
     */
    public function all(): array
    {
        $blogId = (int) get_current_blog_id();
        if ($this->connections === null || $this->cachedBlogId !== $blogId) {
            $this->connections  = $this->repository->all();
            $this->cachedBlogId = $blogId;
        }

        return $this->connections;
    }

    /**
     * @since 0.1.0
     * @return list<Connection>
     */
    public function available(): array
    {
        return array_values(array_filter($this->all(), fn (Connection $c): bool => $this->isAvailable($c)));
    }

    /**
     * Forget the cached list after connections change.
     *
     * @since 0.1.0
     */
    public function flush(): void
    {
        $this->connections  = null;
        $this->cachedBlogId = null;
    }
}
