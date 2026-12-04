<?php
/**
 * The Microsoft Entra tenant a connection signs in to, and the identity-platform addresses built from it.
 *
 * @package MazeSmtp
 * @since   1.3.0
 */

declare(strict_types=1);

namespace MazeSmtp\OAuth;

defined('ABSPATH') || exit;

/**
 * A tenant is one of the keywords, a tenant GUID, or a DNS domain. Only a value that passes {@see self::isValid()} is ever
 * put in an address (BooleanSMTP put the raw value in the URL; this does not, decision 010 and plan 004 choice 6).
 *
 * @since 1.3.0
 */
final class MicrosoftTenant
{
    /** The default: work or school accounts in any tenant, and personal Microsoft accounts. */
    public const DEFAULT = 'common';

    /** The keywords the identity platform accepts in place of a tenant GUID or domain. */
    public const KEYWORDS = ['common', 'organizations', 'consumers'];

    private const GUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private const DOMAIN = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i';

    /**
     * Whether the value is a keyword, a GUID or a domain. The check is anchored, so no slash, query, fragment or space
     * can pass.
     *
     * @since 1.3.0
     */
    public static function isValid(string $tenant): bool
    {
        if (in_array(strtolower($tenant), self::KEYWORDS, true)) {
            return true;
        }

        return preg_match(self::GUID, $tenant) === 1 || preg_match(self::DOMAIN, $tenant) === 1;
    }

    /**
     * The tenant as stored: trimmed, with a keyword in lower case. An empty value becomes the default.
     *
     * @since 1.3.0
     */
    public static function normalize(string $tenant): string
    {
        $tenant = trim($tenant);
        if ($tenant === '') {
            return self::DEFAULT;
        }

        return in_array(strtolower($tenant), self::KEYWORDS, true) ? strtolower($tenant) : $tenant;
    }

    /**
     * An identity-platform address for the tenant, for example `…/{tenant}/oauth2/v2.0/token`.
     *
     * @since 1.3.0
     * @param string $endpoint `authorize` or `token`.
     * @throws \InvalidArgumentException When the tenant or the endpoint is not one this class accepts.
     */
    public static function endpoint(string $tenant, string $endpoint): string
    {
        if (!self::isValid($tenant)) {
            throw new \InvalidArgumentException('The Microsoft tenant is not a keyword, a GUID or a domain.');
        }

        if (!in_array($endpoint, ['authorize', 'token'], true)) {
            throw new \InvalidArgumentException('The Microsoft endpoint is not known.');
        }

        return 'https://login.microsoftonline.com/' . $tenant . '/oauth2/v2.0/' . $endpoint;
    }
}
