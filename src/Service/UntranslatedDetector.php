<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Did the engine actually translate this text?
 *
 * LibreTranslate sometimes returns its input unchanged, or leaves whole sentences of it in the
 * source language (LibreTranslate/LibreTranslate#399, #422). Those come back as a "result", and
 * without this check lingua stores them as finished. The heuristics are deliberately simple:
 *
 * - Whole text unchanged (ignoring case and spacing), when the source has at least two ordinary
 *   words: "Wooden Rolling Pin" back as "Wooden Rolling Pin". A lone name or code ("iPhone 6",
 *   "SKU-123") is allowed through: returning it unchanged is correct.
 * - Mostly unchanged: at least MIN_WORDS ordinary words, and RATIO or more of them reappear
 *   verbatim in the output. One product name left inside a translated sentence stays below that.
 *
 * "Ordinary word" = 4+ letters, so short function words and numbers do not count either way.
 */
final class UntranslatedDetector
{
    public const float RATIO = 0.6;
    public const int MIN_WORDS = 3;

    public static function isUntranslated(string $source, string $translation): bool
    {
        $words = self::words($source);
        if (\count($words) < 2) {
            return false;
        }
        if (self::normalize($source) === self::normalize($translation)) {
            return true;
        }
        if (\count($words) < self::MIN_WORDS) {
            return false;
        }
        $out = array_flip(self::words($translation));
        $kept = \count(array_filter($words, static fn (string $w): bool => isset($out[$w])));

        return $kept / \count($words) >= self::RATIO;
    }

    private static function normalize(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /** @return list<string> lower-cased words of 4+ letters */
    private static function words(string $text): array
    {
        preg_match_all('/\p{L}{4,}/u', mb_strtolower($text), $m);

        return $m[0];
    }
}
