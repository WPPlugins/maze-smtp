<?php
/**
 * The server presets of an SMTP connection.
 *
 * @package MazeSmtp
 * @since   1.4.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Transports;

defined('ABSPATH') || exit;

use MazeSmtp\Mail\Api\SesRegions;

/**
 * A preset is a server an SMTP connection can choose from the Server list, instead of typing its host. Amazon SES is
 * built in. A plugin adds its own servers with the `maze_smtp_server_presets` filter, which receives the list of presets
 * and returns it with its additions. A preset is plain data, so it can be sent to the admin screen as it is.
 *
 * Each preset is an array:
 * - `id` (string, required): lower-case letters, digits and hyphens, starting with a letter, 2 to 40 characters. `custom` is reserved.
 * - `label` (string, required): the name in the Server list, up to 80 characters.
 * - `host` (string) or `host_pattern` (string, required, one of the two): a fixed server name, or a name with `{region}`
 *   in it, filled from `regions`.
 * - `regions` (list of strings, with `host_pattern`): the region codes the list offers, for example `eu-west-1`.
 * - `region_label` (string, optional): the label of the region list, up to 40 characters.
 * - `encryptions` (list, optional): `tls` for STARTTLS, `ssl` for SSL/TLS, `none`. Default `['tls', 'ssl']`: a preset that
 *   allows no encryption must say so.
 * - `port` (int, optional): the port a new connection starts with. Default 587 for STARTTLS and 465 for SSL/TLS.
 * - `auth_required` (bool, optional): the server needs the SMTP username and password. Default false.
 * - `help` (string, optional): one line shown under the Server list, up to 300 characters.
 *
 * A definition that does not validate is skipped, with a developer notice. The built-in Amazon SES preset comes first, and
 * a later definition with the same id is refused, so an add-on cannot replace it.
 *
 * @since 1.4.0
 */
final class SmtpPresets
{
    /**
     * Preset ids: lower-case letters, digits and hyphens, starting with a letter. The patterns end in `\z`, not `$`: `$`
     * also matches before a final newline, which let "ses\n" through.
     */
    public const ID_PATTERN = '/^[a-z][a-z0-9-]{1,39}\z/';

    /** Region codes such as `eu-west-1`, `us-gov-west-1`. */
    public const REGION_PATTERN = '/^[a-z0-9-]{2,32}\z/';

    /**
     * A DNS name: labels of letters, digits and hyphens, none starting or ending with a hyphen, at most 253 characters. A
     * bracketed IPv6 address is checked separately, by {@see isServerName()}.
     */
    public const HOST_PATTERN = '/^(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.?\z/';

    /** The id a custom server uses in the Server list. A preset cannot take it. */
    public const CUSTOM = 'custom';

    public const REGION_PLACEHOLDER = '{region}';

    /**
     * Every valid preset, keyed by id.
     *
     * @since 1.4.0
     * @return array<string, array{id: string, label: string, host: ?string, host_pattern: ?string, regions: list<string>, region_label: string, encryptions: list<string>, port: ?int, auth_required: bool, help: string}>
     */
    public function all(): array
    {
        $builtIn = self::builtIn();
        $offered = apply_filters('maze_smtp_server_presets', $builtIn);
        if (!is_array($offered) || !self::isList($offered)) {
            _doing_it_wrong('maze_smtp_server_presets', 'The maze_smtp_server_presets filter must return a list of presets. The built-in presets are used.', '1.4.0');
            $offered = $builtIn;
        }

        // Amazon SES is always first, from the built-in definition. A filter can add servers but cannot change, replace
        // or remove it: its own copy is compared with the built-in one, and a different copy is refused.
        $ses      = $this->validate($builtIn[0]);
        $presets  = $ses === null ? [] : [$ses['id'] => $ses];
        $sesFound = false;

        foreach (array_values($offered) as $definition) {
            if (is_array($definition) && ($definition['id'] ?? null) === 'ses') {
                $sesFound = true;
                if ($definition !== $builtIn[0]) {
                    $this->refuse('The built-in Amazon SES preset cannot be changed or replaced. The built-in definition is used.');
                }

                continue;
            }

            $preset = $this->validate($definition);
            if ($preset === null) {
                continue;
            }
            if (isset($presets[$preset['id']])) {
                _doing_it_wrong('maze_smtp_server_presets', esc_html(sprintf('The SMTP server preset "%s" is defined twice. The first definition is kept.', $preset['id'])), '1.4.0');

                continue;
            }
            $presets[$preset['id']] = $preset;
        }

        if (!$sesFound) {
            $this->refuse('The built-in Amazon SES preset cannot be removed. It stays in the Server list.');
        }

        return $presets;
    }

    /**
     * One preset by id, or `null` when no valid preset has that id (a plugin that added it was removed, for example).
     *
     * @since 1.4.0
     * @return array{id: string, label: string, host: ?string, host_pattern: ?string, regions: list<string>, region_label: string, encryptions: list<string>, port: ?int, auth_required: bool, help: string}|null
     */
    public function find(string $id): ?array
    {
        return $this->all()[$id] ?? null;
    }

    /**
     * The server name a preset gives for a region: the fixed host, or the pattern with the region filled in. `null` when the
     * preset does not offer that region.
     *
     * @since 1.4.0
     * @param array<string, mixed> $preset
     */
    public function hostFor(array $preset, string $region): ?string
    {
        if (is_string($preset['host'] ?? null)) {
            return $preset['host'];
        }

        $regions = is_array($preset['regions'] ?? null) ? $preset['regions'] : [];
        if (!in_array($region, $regions, true)) {
            return null;
        }

        return str_replace(self::REGION_PLACEHOLDER, $region, (string) ($preset['host_pattern'] ?? ''));
    }

    /**
     * The presets as the admin screen receives them: the same arrays, in order.
     *
     * @since 1.4.0
     * @return list<array<string, mixed>>
     */
    public function offered(): array
    {
        return array_values($this->all());
    }

    /**
     * The presets that ship with MazeSMTP: Amazon SES, one host per region of {@see SesRegions::SMTP}.
     *
     * @since 1.4.0
     * @return list<array<string, mixed>>
     */
    public static function builtIn(): array
    {
        return [
            [
                'id'            => 'ses',
                'label'         => __('Amazon SES', 'maze-smtp'),
                // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- An Amazon SES SMTP host name for the connection, not a script, style or image.
                'host_pattern'  => 'email-smtp.{region}.amazonaws.com',
                'regions'       => SesRegions::SMTP,
                'region_label'  => __('Amazon SES region', 'maze-smtp'),
                'encryptions'   => ['tls', 'ssl'],
                'auth_required' => true,
                'help'          => __('Use the SMTP credentials that Amazon SES gives you, not the IAM access key.', 'maze-smtp'),
            ],
            [
                'id'            => 'elastic-email',
                'label'         => __('Elastic Email', 'maze-smtp'),
                'host'          => 'smtp.elasticemail.com',
                'encryptions'   => ['tls', 'ssl'],
                'auth_required' => true,
                'help'          => __('Use an SMTP credential from your Elastic Email account, made in its dashboard. The API key does not work as the SMTP password.', 'maze-smtp'),
            ],
            [
                'id'            => 'brevo',
                'label'         => __('Brevo', 'maze-smtp'),
                'host'          => 'smtp-relay.brevo.com',
                'encryptions'   => ['tls', 'ssl'],
                'auth_required' => true,
                'help'          => __('Use the SMTP login and SMTP key shown in Brevo under SMTP & API. The Brevo API key is a different credential.', 'maze-smtp'),
            ],
            [
                'id'            => 'sendlayer',
                'label'         => __('SendLayer', 'maze-smtp'),
                'host'          => 'smtp.sendlayer.net',
                'port'          => 587,
                'encryptions'   => ['tls'],
                'auth_required' => true,
                'help'          => __('Use the username and password under SMTP Credentials in SendLayer.', 'maze-smtp'),
            ],
        ];
    }

    /**
     * The preset in its normalized form, or `null` when the definition is not valid.
     *
     * @return array{id: string, label: string, host: ?string, host_pattern: ?string, regions: list<string>, region_label: string, encryptions: list<string>, port: ?int, auth_required: bool, help: string}|null
     */
    protected function validate(mixed $definition): ?array
    {
        if (!is_array($definition)) {
            $this->refuse('Each SMTP server preset must be an array.');

            return null;
        }

        $id = $definition['id'] ?? null;
        if (!is_string($id) || !preg_match(self::ID_PATTERN, $id) || $id === self::CUSTOM) {
            $this->refuse('An SMTP server preset needs an id of lower-case letters, digits and hyphens, starting with a letter, and not "custom".');

            return null;
        }

        $label = is_string($definition['label'] ?? null) ? trim(sanitize_text_field($definition['label'])) : '';
        if ($label === '' || mb_strlen($label) > 80) {
            $this->refuse(sprintf('The SMTP server preset "%s" needs a label of up to 80 characters.', $id));

            return null;
        }

        $host    = is_string($definition['host'] ?? null) ? strtolower(trim($definition['host'])) : '';
        $pattern = is_string($definition['host_pattern'] ?? null) ? strtolower(trim($definition['host_pattern'])) : '';
        if (($host === '') === ($pattern === '')) {
            $this->refuse(sprintf('The SMTP server preset "%s" needs exactly one of host or host_pattern.', $id));

            return null;
        }

        $regions = [];
        if ($pattern !== '') {
            $offered = is_array($definition['regions'] ?? null) ? $definition['regions'] : [];
            if (!str_contains($pattern, self::REGION_PLACEHOLDER) || $offered === [] || !self::isList($offered)) {
                $this->refuse(sprintf('The SMTP server preset "%s" needs a host_pattern with {region} in it, and a list of regions.', $id));

                return null;
            }
            foreach ($offered as $region) {
                if (!is_string($region) || !preg_match(self::REGION_PATTERN, $region)
                    || !$this->isServerName(str_replace(self::REGION_PLACEHOLDER, $region, $pattern))) {
                    $this->refuse(sprintf('The SMTP server preset "%s" has a region that does not make a valid server name.', $id));

                    return null;
                }
                $regions[] = $region;
            }
            $regions = array_values(array_unique($regions));
        } elseif (!$this->isServerName($host)) {
            $this->refuse(sprintf('The SMTP server preset "%s" has a host that is not a server name.', $id));

            return null;
        } elseif (array_key_exists('regions', $definition) && $definition['regions'] !== null) {
            // A fixed host has no region list, so a region list would be ignored: refused rather than left unread.
            $this->refuse(sprintf('The SMTP server preset "%s" has regions, but regions go only with host_pattern.', $id));

            return null;
        }

        $encryptions = $definition['encryptions'] ?? ['tls', 'ssl'];
        if (!is_array($encryptions) || $encryptions === [] || !self::isList($encryptions)) {
            $this->refuse(sprintf('The SMTP server preset "%s" needs a list of encryptions: tls, ssl or none.', $id));

            return null;
        }
        foreach ($encryptions as $encryption) {
            if (!in_array($encryption, SmtpTransport::ENCRYPTIONS, true)) {
                $this->refuse(sprintf('The SMTP server preset "%s" has an encryption that is not tls, ssl or none.', $id));

                return null;
            }
        }

        $port = $definition['port'] ?? null;
        if ($port !== null && (!is_int($port) || $port < 1 || $port > 65535)) {
            $this->refuse(sprintf('The SMTP server preset "%s" has a port outside 1 to 65535.', $id));

            return null;
        }

        $auth = $definition['auth_required'] ?? false;
        if (!is_bool($auth)) {
            $this->refuse(sprintf('The SMTP server preset "%s" needs auth_required set to true or false.', $id));

            return null;
        }

        $regionLabel = $this->text($definition, 'region_label', 40);
        $help        = $this->text($definition, 'help', 300);
        if ($regionLabel === null || $help === null) {
            $this->refuse(sprintf('The SMTP server preset "%s" needs a region_label of up to 40 characters and help of up to 300 characters.', $id));

            return null;
        }

        return [
            'id'            => $id,
            'label'         => $label,
            'host'          => $host !== '' ? $host : null,
            'host_pattern'  => $pattern !== '' ? $pattern : null,
            'regions'       => $regions,
            'region_label'  => $regionLabel !== '' ? $regionLabel : __('Region', 'maze-smtp'),
            'encryptions'   => array_values(array_unique($encryptions)),
            'port'          => $port,
            'auth_required' => $auth,
            'help'          => $help,
        ];
    }

    /**
     * An optional text field: '' when it is absent, the trimmed text when it fits the limit, and `null` when it is not text
     * or is longer than the limit. A longer text is refused, not cut.
     *
     * @param array<string, mixed> $definition
     */
    protected function text(array $definition, string $key, int $limit): ?string
    {
        $value = $definition[$key] ?? null;
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            return null;
        }

        $text = trim(sanitize_text_field($value));

        return mb_strlen($text) > $limit ? null : $text;
    }

    /**
     * Whether a value is a list: keys 0, 1, 2 ... in order. Written out, because array_is_list() needs WordPress 6.5
     * and this plugin supports 6.0.
     *
     * @param array<mixed> $value
     */
    private static function isList(array $value): bool
    {
        return $value === array_values($value);
    }

    /**
     * A server name: a DNS name, or a bracketed IPv6 address such as `[2001:db8::1]`. The address inside the brackets is
     * checked as an address, so `[:::]` and `[.]` are refused.
     */
    protected function isServerName(string $host): bool
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        return preg_match(self::HOST_PATTERN, $host) === 1;
    }

    /**
     * A developer error: the preset is skipped and the notice shows when debugging.
     */
    protected function refuse(string $message): void
    {
        _doing_it_wrong('maze_smtp_server_presets', esc_html($message), '1.4.0');
    }
}
