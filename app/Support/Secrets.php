<?php
/**
 * Encryption for stored credentials.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Support;

defined('ABSPATH') || exit;

/**
 * Encrypts connection secrets (SMTP passwords, API keys) before they reach the database, with libsodium's
 * authenticated secret box (XSalsa20-Poly1305; WordPress ships a polyfill where the extension is missing).
 *
 * The key comes from the `MAZE_SMTP_SECRET_KEY` constant when `wp-config.php` defines one, else from unique,
 * non-default WordPress key/salt constants. It never falls back to `wp_salt()` because WordPress may keep its
 * generated fallback salt in the database. Changing the key or salts makes stored secrets unreadable: the connection
 * reports it and the owner enters the secret again.
 *
 * A secret can also live outside the database entirely, as a `MAZE_SMTP_<NAME>` constant in `wp-config.php` (see
 * {@see constant()}); a defined constant wins over a stored value.
 *
 * @since 0.1.0
 */
class Secrets
{
    /** Marks a value this class encrypted (version 1 of the format). */
    public const PREFIX = 'mzs1:';

    /** Minimum length for externally stored key material, in bytes. */
    public const MIN_KEY_LENGTH = 32;

    /**
     * @since 0.1.0
     */
    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $key   = $this->key();
        if ($key === null) {
            throw new \RuntimeException('MazeSMTP needs MAZE_SMTP_SECRET_KEY or unique AUTH_KEY and AUTH_SALT constants in wp-config.php to encrypt connection credentials.');
        }

        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
    }

    /**
     * Whether the site has encryption material outside the database.
     *
     * @since 0.1.0
     */
    public function canEncrypt(): bool
    {
        return $this->key() !== null;
    }

    /**
     * The plain secret, or `null` when the value is empty, was changed, or was encrypted with another key.
     *
     * @since 0.1.0
     */
    public function decrypt(?string $stored): ?string
    {
        if ($stored === null || !str_starts_with($stored, self::PREFIX)) {
            return null;
        }

        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }

        $key = $this->key();
        if ($key === null) {
            return null;
        }

        try {
            $plain = sodium_crypto_secretbox_open(
                substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                $key
            );
        } catch (\SodiumException) {
            return null;
        }

        return $plain === false ? null : $plain;
    }

    /**
     * The value of the `MAZE_SMTP_<NAME>` constant (for example `MAZE_SMTP_SMTP_PASSWORD`), or `null` when it is
     * not defined or empty.
     *
     * @since 0.1.0
     */
    public function constant(string $name): ?string
    {
        $constant = 'MAZE_SMTP_' . strtoupper($name);
        if (!defined($constant)) {
            return null;
        }

        $value = constant($constant);

        return is_string($value) && $value !== '' ? $value : null;
    }

    protected function key(): ?string
    {
        $material = $this->material();
        if ($material === null || strlen($material) < self::MIN_KEY_LENGTH) {
            return null;
        }

        return sodium_crypto_generichash('maze-smtp|' . $material, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    /**
     * Resolve a key without reading secrets from the database.
     */
    protected function material(): ?string
    {
        if (
            defined('MAZE_SMTP_SECRET_KEY')
            && is_string(MAZE_SMTP_SECRET_KEY)
            && strlen(MAZE_SMTP_SECRET_KEY) >= self::MIN_KEY_LENGTH
        ) {
            return MAZE_SMTP_SECRET_KEY;
        }

        $names  = ['AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_KEY', 'SECURE_AUTH_SALT', 'LOGGED_IN_KEY', 'LOGGED_IN_SALT', 'NONCE_KEY', 'NONCE_SALT', 'SECRET_KEY', 'SECRET_SALT'];
        $values = [];
        foreach ($names as $name) {
            if (defined($name) && is_string(constant($name))) {
                $values[$name] = constant($name);
            }
        }

        $counts = array_count_values(array_filter($values, static fn (string $value): bool => $value !== ''));
        $valid  = static function (string $name) use ($values, $counts): ?string {
            $value = $values[$name] ?? '';
            if (
                $value === ''
                || strlen($value) < self::MIN_KEY_LENGTH
                || strcasecmp($value, 'put your unique phrase here') === 0
                || ($counts[$value] ?? 0) > 1
            ) {
                return null;
            }

            return $value;
        };

        // Match WordPress's external auth material when it is properly configured, while refusing its DB fallback.
        $key  = $valid('AUTH_KEY') ?? $valid('SECRET_KEY');
        $salt = $valid('AUTH_SALT') ?? $valid('SECRET_SALT');

        return $key !== null && $salt !== null ? $key . $salt : null;
    }
}
