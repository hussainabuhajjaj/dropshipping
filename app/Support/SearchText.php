<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

/** Folds text the same way when it is indexed (products.searchable_text) and when it is searched. */
final class SearchText
{
    /** Lower-case, accent-free Latin; Arabic without vowel marks, spelling variants or a leading "ال". */
    public static function normalize(string $text, bool $keepOperators = false): string
    {
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text);
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي']);
        $text = (string) preg_replace('/(?<!\p{Arabic})ال(?=\p{Arabic}{3})/u', '', $text);
        $text = (string) preg_replace_callback('/[^\x00-\x7F\p{Arabic}]+/u', fn (array $m): string => Str::ascii($m[0]), $text);
        $text = (string) preg_replace($keepOperators ? '/[^\p{L}\p{N}\s+\-]/u' : '/[^\p{L}\p{N}\s]/u', ' ', $text);

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }
}
