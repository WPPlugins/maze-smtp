<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Database;

defined('ABSPATH') || exit;

// Laravel 13.x: Illuminate\Database\LostConnectionException
/**
 * The database ended an open transaction on its own (a deadlock) or the connection it ran on was
 * lost and replaced. Its writes are gone; until the transaction is rolled back, the driver runs no
 * further statement, because each would otherwise be saved on its own, outside any transaction.
 *
 * @since 0.2.0
 */
class LostConnectionException extends QueryException
{
}
