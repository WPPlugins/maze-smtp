<?php
/**
 * The Amazon SES regions MazeSMTP offers.
 *
 * @package MazeSmtp
 * @since   1.4.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Api;

defined('ABSPATH') || exit;

/**
 * The regions come from AWS's SES endpoint table, read on 2026-12-04 (34 API endpoints, 19 SMTP endpoints). The SMTP list
 * is a subset of the API list. `me-central-1` is not listed: AWS names it in the SMTP notes but has no endpoint row. The
 * lists are re-read from AWS before each release, and a test checks the counts and the subset.
 *
 * @since 1.4.0
 */
final class SesRegions
{
    /** The region a new connection starts with. */
    public const DEFAULT = 'us-east-1';

    /** Regions with an SES API endpoint (`email.<region>.amazonaws.com`). */
    public const API = [
        'us-east-1', 'us-east-2', 'us-west-1', 'us-west-2',
        'af-south-1', 'ap-east-2', 'ap-northeast-1', 'ap-northeast-2', 'ap-northeast-3', 'ap-south-1', 'ap-south-2',
        'ap-southeast-1', 'ap-southeast-2', 'ap-southeast-3', 'ap-southeast-4', 'ap-southeast-5', 'ap-southeast-6',
        'ap-southeast-7', 'ca-central-1', 'ca-west-1', 'eu-central-1', 'eu-central-2', 'eu-north-1', 'eu-south-1',
        'eu-south-2', 'eu-west-1', 'eu-west-2', 'eu-west-3', 'il-central-1', 'me-south-1', 'mx-central-1', 'sa-east-1',
        'us-gov-east-1', 'us-gov-west-1',
    ];

    /** Regions with an SMTP endpoint (`email-smtp.<region>.amazonaws.com`). */
    public const SMTP = [
        'us-east-1', 'us-east-2', 'us-west-1', 'us-west-2',
        'ap-northeast-1', 'ap-northeast-2', 'ap-northeast-3', 'ap-south-1', 'ap-southeast-1', 'ap-southeast-2',
        'ca-central-1', 'eu-central-1', 'eu-north-1', 'eu-west-1', 'eu-west-2', 'eu-west-3', 'sa-east-1',
        'us-gov-east-1', 'us-gov-west-1',
    ];

    public static function isApi(string $region): bool
    {
        return in_array($region, self::API, true);
    }

    public static function isSmtp(string $region): bool
    {
        return in_array($region, self::SMTP, true);
    }

    /**
     * The API host of a region, or `null` when the region is not offered.
     *
     * @since 1.4.0
     */
    public static function apiHost(string $region): ?string
    {
        // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- The Amazon SES API host name, not a script, style or image.
        return self::isApi($region) ? 'email.' . $region . '.amazonaws.com' : null;
    }

    /**
     * The SMTP host of a region, or `null` when AWS offers no SMTP endpoint there.
     *
     * @since 1.4.0
     */
    public static function smtpHost(string $region): ?string
    {
        // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- The Amazon SES SMTP host name, not a script, style or image.
        return self::isSmtp($region) ? 'email-smtp.' . $region . '.amazonaws.com' : null;
    }
}
