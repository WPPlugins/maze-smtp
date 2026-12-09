<?php
/**
 * The translations the admin app needs, in the shape wp.i18n reads.
 *
 * @package MazeSmtp
 * @since   1.5.0
 */

declare(strict_types=1);

namespace MazeSmtp\I18n;

defined('ABSPATH') || exit;

/**
 * Builds the Jed locale data for `wp.i18n.setLocaleData()` from the translations WordPress already loaded for the
 * `maze-smtp` text domain (decision 017). The app's strings come from the same language pack as the PHP ones, so no
 * per-script JSON file is involved and the hashed Vite filename does not matter. English sites and untranslated strings
 * add nothing: the app falls back to the source text.
 *
 * @since 1.5.0
 */
final class JsLocaleData
{
    public const DOMAIN = 'maze-smtp';

    /**
     * @param iterable<mixed>  $entries     Translation entries, each with a `singular` text and `translations`.
     * @param list<string>     $only        The source texts to keep (JsStringCatalog::keys()).
     * @return array<string, mixed>|null    Null when there is nothing to send.
     */
    public static function build(iterable $entries, string $locale, string $pluralForms, array $only): ?array
    {
        $wanted = array_flip($only);
        $data   = [];
        foreach ($entries as $entry) {
            if (!is_object($entry) || !isset($entry->singular) || !is_string($entry->singular)) {
                continue;
            }
            $singular = $entry->singular;
            if ($singular === '' || !isset($wanted[$singular])) {
                continue;
            }
            $translations = array_values(array_map('strval', (array) ($entry->translations ?? [])));
            if ($translations === [] || implode('', $translations) === '') {
                continue;
            }
            $data[$singular] = $translations;
        }
        if ($data === []) {
            return null;
        }

        return ['' => ['domain' => self::DOMAIN, 'lang' => $locale, 'plural_forms' => $pluralForms]] + $data;
    }

    /**
     * The inline script that registers the data, or null when there is none.
     *
     * @param array<string, mixed>|null $data
     */
    public static function script(?array $data): ?string
    {
        if ($data === null) {
            return null;
        }

        return 'wp.i18n.setLocaleData(' . (string) wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ', ' . (string) wp_json_encode(self::DOMAIN) . ');';
    }
}
