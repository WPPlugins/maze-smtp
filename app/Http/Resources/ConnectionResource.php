<?php
/**
 * Connection JSON shape.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Http\Resources;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\Connections;
use MazeSmtp\Mail\Transports\TransportRegistry;
use MazeSmtp\Models\Connection;
use MazeSmtp\Support\Settings;

/**
 * Turns a connection into the shape the REST API and the abilities return: the transport settings are the mailer's
 * public view, credentials are never serialised.
 *
 * @since 1.0.0
 */
final class ConnectionResource
{
    /**
     * @since 1.0.0
     * @return array<string, mixed>
     */
    public static function present(Connection $connection, Connections $connections, TransportRegistry $transports, Settings $settings): array
    {
        return [
            'id'                => $connection->id,
            'name'              => $connection->name,
            'mailer'            => $connection->mailer,
            'from_email'        => $connection->from_email,
            'from_name'         => (string) $connection->from_name,
            'enabled'           => (bool) $connection->enabled,
            'force_from_email'  => (bool) $connection->force_from_email,
            'force_from_name'   => (bool) $connection->force_from_name,
            'return_path'       => (bool) $connection->return_path,
            'available'         => $connections->isAvailable($connection),
            'problem'           => $connections->problem($connection),
            'settings'          => $transports->get((string) $connection->mailer)?->publicSettings($connection) ?? [],
            'is_default'        => $settings->int('default_connection_id') === $connection->id,
            'is_fallback'       => $settings->int('fallback_connection_id') === $connection->id,
        ];
    }

    /**
     * Connection information for AI abilities, omitting the SMTP username credential.
     *
     * @since 1.0.0
     * @return array<string, mixed>
     */
    public static function presentForAbility(Connection $connection, Connections $connections, TransportRegistry $transports, Settings $settings): array
    {
        $resource = self::present($connection, $connections, $transports, $settings);
        // The sender's account address is withheld the same way: the SMTP username, and the Google account that signed in.
        unset($resource['settings']['username'], $resource['settings']['oauth_account_email']);

        foreach (['name' => 80, 'mailer' => 32, 'from_email' => 254, 'from_name' => 80] as $field => $limit) {
            if (is_string($resource[$field]) && mb_strlen($resource[$field]) > $limit) {
                $resource[$field] = mb_substr($resource[$field], 0, $limit);
            }
        }

        return $resource;
    }
}
