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
 * Google (1.2.0) and Microsoft 365 (1.3.0) are registered. A provider comes in as one entry here.
 *
 * @since 1.2.0
 */
final class OAuthProviderRegistry
{
    public const GOOGLE = 'google';

    public const MICROSOFT = 'microsoft';

    /**
     * @since 1.2.0
     * @return array<string, array{label: string, mailer: string}>
     */
    public static function providers(): array
    {
        return [
            self::GOOGLE    => ['label' => 'Google Workspace', 'mailer' => 'google'],
            self::MICROSOFT => ['label' => 'Microsoft 365', 'mailer' => 'microsoft'],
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
