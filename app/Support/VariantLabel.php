<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Arabic names for supplier sizes and colours, for display only. Stored variants, order snapshots
 * and what is sent to CJ keep the supplier's text. Unknown words stay as they are.
 */
final class VariantLabel
{
    /** @var array<string, string>|null */
    private static ?array $words = null;

    public static function display(string $label): string
    {
        return app()->getLocale() === 'ar' ? self::arabic($label) : $label;
    }

    public static function arabic(string $label): string
    {
        if (($whole = self::word($label)) !== null) {
            return $whole;
        }

        $parts = self::split($label, '~[/|,\-]~');
        $arabic = array_map(fn (string $part): string => self::word($part) ?? $part, $parts);

        return $arabic === $parts ? $label : implode(' / ', $arabic);
    }

    /**
     * @param  iterable<array<string, mixed>|null>  $options  each variant's options
     * @return array<string, string> supplier text (whole value and each part the picker may show) => Arabic
     */
    public static function map(iterable $options): array
    {
        $map = [];
        $used = [];
        foreach ($options as $values) {
            foreach (array_filter((array) $values, 'is_scalar') as $value) {
                $value = trim((string) $value);
                $candidates = [$value];
                foreach (['~/~', '~\|~', '~-~', '~,~'] as $separator) {
                    $candidates = [...$candidates, ...self::split($value, $separator)];
                }
                foreach ($candidates as $raw) {
                    if (isset($map[$raw]) || ($arabic = self::arabic($raw)) === $raw) {
                        continue;
                    }
                    // Two supplier colours with one Arabic name must stay tellable apart.
                    $owner = $used[$arabic] ??= mb_strtolower($raw);
                    $map[$raw] = $owner === mb_strtolower($raw) ? $arabic : "{$arabic} ({$raw})";
                }
            }
        }

        return $map;
    }

    /** @return list<string> */
    private static function split(string $value, string $separator): array
    {
        return array_values(array_filter(array_map('trim', preg_split($separator, $value) ?: []), fn (string $part): bool => $part !== ''));
    }

    private static function word(string $text): ?string
    {
        self::$words ??= json_decode((string) file_get_contents(resource_path('data/variant-options-ar.json')), true) ?: [];

        return self::$words[mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($text)))] ?? null;
    }
}
