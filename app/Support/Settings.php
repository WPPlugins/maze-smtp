<?php
/**
 * Typed plugin settings.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Support;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\WordPress\Settings\SettingsRepository;

/**
 * The plugin's settings with their defaults, read and written through the framework's settings store.
 *
 * @since 0.1.0
 */
class Settings
{
    /**
     * Every setting and its default.
     *
     * @since 0.1.0
     * @var array<string, mixed>
     */
    public const DEFAULTS = [
        'default_connection_id'  => 0,     // 0: the first enabled connection, else PHP mail.
        'fallback_connection_id' => 0,     // 0: no fallback.
        'retry_enabled'          => true,  // Three automatic retries for temporary failures.
        'simulate'               => false, // Log every message and send nothing.
        'log_body'               => true,  // Keep the body in the log after the message is final.
        'retention_days'         => 30,    // 0 keeps logs forever.
        'delete_data_on_uninstall' => false,
        'abilities_enabled'      => false, // Register the WordPress Abilities (AI tools) with core AI; nothing registers while off.
        'abilities_allow_actions' => false, // Additionally allow the test-connection action ability.
    ];

    public function __construct(protected SettingsRepository $store)
    {
    }

    /**
     * One setting, cast to the type of its default.
     *
     * @since 0.1.0
     */
    public function get(string $key): mixed
    {
        if (!array_key_exists($key, self::DEFAULTS)) {
            throw new \InvalidArgumentException(esc_html("Unknown MazeSMTP setting \"{$key}\"."));
        }

        return $this->cast($key, $this->store->get($key, self::DEFAULTS[$key]));
    }

    /**
     * Every setting.
     *
     * @since 0.1.0
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $values = [];
        foreach (array_keys(self::DEFAULTS) as $key) {
            $values[$key] = $this->get($key);
        }

        return $values;
    }

    /**
     * Save known settings; unknown keys are ignored. Every key is attempted, so one refused write does not stop the rest.
     *
     * @since 0.1.0
     * @param array<string, mixed> $values
     * @return list<string> The keys the store refused to save.
     */
    public function update(array $values): array
    {
        $refused = [];
        foreach ($values as $key => $value) {
            if (array_key_exists($key, self::DEFAULTS) && !$this->store->set($key, $this->cast($key, $value))) {
                $refused[] = $key;
            }
        }

        return $refused;
    }

    public function bool(string $key): bool
    {
        return (bool) $this->get($key);
    }

    public function int(string $key): int
    {
        return (int) $this->get($key);
    }

    protected function cast(string $key, mixed $value): mixed
    {
        return match (gettype(self::DEFAULTS[$key])) {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'integer' => max(0, (int) $value),
            default   => $value,
        };
    }
}
