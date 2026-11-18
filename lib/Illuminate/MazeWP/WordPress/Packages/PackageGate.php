<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Packages;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Foundation\Application;

// Maze-native: Laravel loads packages through Composer, which plugins sharing one WordPress site cannot do safely
/**
 * Reads the markers `mazemvc sync` writes in each package copy (`packages/<name>/.maze-package`) and says whether
 * a package can run: it is installed, the packages it needs are installed at a matching version, and the
 * framework copy it runs on is inside its range. A plugin or add-on calls it at boot and turns one feature off
 * with a notice instead of failing, for example after the host plugin moved to a framework the package does not
 * support yet.
 *
 * @since 0.5.0
 */
final class PackageGate
{
    /**
     * Markers by Composer package name.
     *
     * @var array<string, array{package: string, name: string, version: string, requires: array<string, string>, framework: string}>
     */
    private array $markers = [];

    /**
     * @param string $packagesDirectory The consumer's `packages/` directory.
     */
    public function __construct(string $packagesDirectory)
    {
        foreach (glob(rtrim($packagesDirectory, '/') . '/*/.maze-package') ?: [] as $file) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file inside the plugin.
            $data = json_decode((string) file_get_contents($file), true);
            if (!is_array($data) || !is_string($data['package'] ?? null) || !is_string($data['version'] ?? null)) {
                continue;
            }
            $requires = [];
            foreach ((array) ($data['requires'] ?? []) as $package => $constraint) {
                $requires[(string) $package] = (string) $constraint;
            }
            $this->markers[$data['package']] = [
                'package'   => $data['package'],
                'name'      => (string) ($data['name'] ?? ''),
                'version'   => $data['version'],
                'requires'  => $requires,
                'framework' => (string) ($data['framework'] ?? ''),
            ];
        }
    }

    /**
     * The installed version of a package, or null when it is not installed.
     */
    public function version(string $package): ?string
    {
        return $this->markers[$package]['version'] ?? null;
    }

    /**
     * Whether the package can run on this framework version.
     *
     * @param string|null $frameworkVersion The framework copy's version; {@see Application::VERSION} when null.
     */
    public function compatible(string $package, ?string $frameworkVersion = null): bool
    {
        return $this->problems($package, $frameworkVersion) === [];
    }

    /**
     * Why a package cannot run, in technical terms; empty when it can.
     *
     * @param string|null $frameworkVersion The framework copy's version; {@see Application::VERSION} when null.
     * @return list<string>
     */
    public function problems(string $package, ?string $frameworkVersion = null): array
    {
        $marker = $this->markers[$package] ?? null;
        if ($marker === null) {
            return ["{$package} is not installed"];
        }

        $problems  = [];
        $framework = $frameworkVersion ?? Application::VERSION;
        if ($marker['framework'] !== '' && !self::satisfies($framework, $marker['framework'])) {
            $problems[] = "{$package} runs on framework {$marker['framework']}, this copy is {$framework}";
        }
        foreach ($marker['requires'] as $required => $constraint) {
            $version = $this->version($required);
            if ($version === null) {
                $problems[] = "{$package} needs {$required} {$constraint}, which is not installed";
            } elseif (!self::satisfies($version, $constraint)) {
                $problems[] = "{$package} needs {$required} {$constraint}, found {$version}";
            }
        }

        return $problems;
    }

    /**
     * Whether a version satisfies a Composer-style constraint: `*`, exact, `x.y.*`, `>=x.y`, `^x.y`, `~x.y`,
     * alternatives joined by `||` (the forms package manifests use).
     */
    public static function satisfies(string $version, string $constraint): bool
    {
        $version = ltrim(trim($version), 'v');
        foreach (explode('||', $constraint) as $part) {
            if (self::satisfiesOne($version, trim($part))) {
                return true;
            }
        }

        return false;
    }

    private static function satisfiesOne(string $version, string $constraint): bool
    {
        if ($constraint === '' || $constraint === '*') {
            return true;
        }
        if (str_starts_with($constraint, '>=')) {
            return version_compare($version, self::pad(substr($constraint, 2)), '>=');
        }
        if (str_ends_with($constraint, '.*')) {
            $base = substr($constraint, 0, -2);

            return $version === $base || str_starts_with($version, $base . '.');
        }
        if ($constraint[0] === '^' || $constraint[0] === '~') {
            $base = self::pad(substr($constraint, 1));

            return version_compare($version, $base, '>=') && version_compare($version, self::upper($constraint), '<');
        }

        return version_compare($version, self::pad(ltrim($constraint, '=v')), '==');
    }

    /**
     * The first version a `^` or `~` constraint excludes, as Composer reads it: `^1.2` → 2.0.0, `^0.3` → 0.4.0,
     * `^0.0.3` → 0.0.4, `~1.2` → 2.0.0, `~1.2.3` → 1.3.0.
     */
    private static function upper(string $constraint): string
    {
        $given                   = count(explode('.', trim(substr($constraint, 1))));
        [$major, $minor, $patch] = array_map('intval', explode('.', self::pad(substr($constraint, 1))));
        if ($constraint[0] === '~') {
            return $given >= 3 ? $major . '.' . ($minor + 1) . '.0' : ($major + 1) . '.0.0';
        }
        if ($major > 0) {
            return ($major + 1) . '.0.0';
        }
        if ($minor > 0 || $given < 3) {
            return '0.' . ($minor + 1) . '.0';
        }

        return '0.0.' . ($patch + 1);
    }

    private static function pad(string $version): string
    {
        $parts = explode('.', trim($version));
        while (count($parts) < 3) {
            $parts[] = '0';
        }

        return implode('.', array_slice($parts, 0, 3));
    }
}
