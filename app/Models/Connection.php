<?php
/**
 * Connection model.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Models;

defined('ABSPATH') || exit;

/**
 * An in-memory connection record with exactly one sender identity.
 *
 * @since 0.1.0
 */
final class Connection
{
    public int $id = 0;

    public string $name = '';

    /** The mailer key: `php`, `smtp`, `mailgun`, `ses`, `cloudflare`, `elastic_email`, and the others the transport registry holds. */
    public string $mailer = 'php';

    public string $from_email = '';

    public ?string $from_name = null;

    /** @var array<string, mixed> Mailer settings; secrets are stored encrypted. */
    public array $settings = [];

    public bool $enabled = true;

    public bool $force_from_email = true;

    public bool $force_from_name = false;

    public bool $return_path = true;

    public ?string $created_at = null;

    public ?string $updated_at = null;

    /** @param array<string, mixed> $attributes */
    public function __construct(array $attributes = [])
    {
        foreach ($attributes as $key => $value) {
            $this->setAttribute($key, $value);
        }
    }

    public function setAttribute(string $key, mixed $value): static
    {
        switch ($key) {
            case 'id':
                $this->id = (int) $value;
                break;
            case 'name':
                $this->name = (string) $value;
                break;
            case 'mailer':
                $this->mailer = (string) $value;
                break;
            case 'from_email':
                $this->from_email = (string) $value;
                break;
            case 'from_name':
                $this->from_name = $value === null ? null : (string) $value;
                break;
            case 'settings':
                if (is_string($value)) {
                    $value = json_decode($value, true);
                }
                $this->settings = is_array($value) ? $value : [];
                break;
            case 'enabled':
                $this->enabled = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                break;
            case 'force_from_email':
                $this->force_from_email = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                break;
            case 'force_from_name':
                $this->force_from_name = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                break;
            case 'return_path':
                $this->return_path = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                break;
            case 'created_at':
                $this->created_at = $value === null ? null : (string) $value;
                break;
            case 'updated_at':
                $this->updated_at = $value === null ? null : (string) $value;
                break;
            default:
                throw new \InvalidArgumentException('Unknown MazeSMTP connection field.');
        }

        return $this;
    }

    /**
     * A setting of this connection's mailer.
     *
     * @since 0.1.0
     */
    public function setting(string $key, mixed $default = null): mixed
    {
        return $this->settings[$key] ?? $default;
    }

    /**
     * Hydrate a connection record stored in Maze's shared settings table.
     *
     * @param array<string, mixed> $record
     */
    public static function fromRecord(array $record): self
    {
        return new self($record);
    }

    /**
     * Convert the model to the scalar/array record stored in the shared entity option.
     *
     * @return array<string, mixed>
     */
    public function toRecord(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'mailer' => $this->mailer,
            'from_email' => $this->from_email,
            'from_name' => $this->from_name,
            'settings' => $this->settings,
            'enabled' => (bool) $this->enabled,
            'force_from_email' => (bool) $this->force_from_email,
            'force_from_name' => (bool) $this->force_from_name,
            'return_path' => (bool) $this->return_path,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
