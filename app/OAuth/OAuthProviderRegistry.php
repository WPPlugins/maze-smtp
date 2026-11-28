<?php
/**
 * The OAuth providers MazeSMTP connects to.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\OAuth;

defined('ABSPATH') || exit;

/**
 * Only Google is registered in 1.2.0. Microsoft and other providers come in later releases, each as one entry here.
 *
 * @since 1.2.0
 */
final class OAuthProviderRegistry
{
    public const GOOGLE = 'google';

    /**
     * @since 1.2.0
     * @return array<string, array{label: string, mailer: string}>
     */
    public static function providers(): array
    {
        return [
            self::GOOGLE => ['label' => 'Google Workspace', 'mailer' => 'google'],
        ];
    }

    /**
     * @since 1.2.0
     */
    public static function has(string $provider): bool
    {
        return array_key_exists($provider, self::providers());
    }
}
