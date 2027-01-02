<?php

namespace App\Domain\Pack;

/**
 * Runtime localization of industry-pack metadata (labels, names, titles,
 * messages, dictionary labels). The YAML/source and installed definitions stay
 * in Chinese (the zh_CN source); optional English dictionaries live at
 * packs/<pack>/i18n/en.json and are applied on output when the request locale
 * is English. Unknown strings fall back to the source text.
 */
final class PackI18n
{
    /** @var array<string, string>|null */
    private static ?array $translations = null;

    public static function isEnglish(): bool
    {
        $locale = strtolower(str_replace('_', '-', (string) app()->getLocale()));

        return str_starts_with($locale, 'en');
    }

    public static function t(mixed $text): mixed
    {
        if (! is_string($text) || $text === '' || ! self::isEnglish()) {
            return $text;
        }

        return self::translations()[$text] ?? $text;
    }

    /**
     * Translate the display-oriented keys of a metadata array.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public static function apply(array $data, array $keys = ['label', 'name', 'title', 'description', 'help', 'placeholder', 'message']): array
    {
        if (! self::isEnglish()) {
            return $data;
        }

        foreach ($keys as $key) {
            if (isset($data[$key]) && is_string($data[$key])) {
                $data[$key] = self::t($data[$key]);
            }
        }

        return $data;
    }

    /**
     * @return array<string, string>
     */
    public static function translations(): array
    {
        if (self::$translations !== null) {
            return self::$translations;
        }

        $map = [];
        $base = rtrim((string) config('pack.packs_path', base_path('packs')), '/\\');
        $files = glob($base.'/*/i18n/en.json');

        if (is_array($files)) {
            sort($files, SORT_STRING);

            foreach ($files as $file) {
                $raw = @file_get_contents($file);
                $data = is_string($raw) ? json_decode($raw, true) : null;

                if (! is_array($data)) {
                    continue;
                }

                foreach ($data as $source => $translated) {
                    if (is_string($source) && $source !== '' && is_string($translated) && $translated !== '' && ! isset($map[$source])) {
                        $map[$source] = $translated;
                    }
                }
            }
        }

        return self::$translations = $map;
    }

    public static function reset(): void
    {
        self::$translations = null;
    }
}
