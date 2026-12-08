<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Core\Date\Locale;

/**
 * Locale helper (BCP-47-ish parsing and normalization).
 *
 * Normalized form uses underscores and Title/UPPER casing:
 *   language   -> lowercase   (en)
 *   script     -> Titlecase   (Latn, Cyrl)
 *   region     -> UPPERCASE   (US, RS)
 *   variant    -> as-is
 *
 * Examples:
 *   "EN-us"        -> "en_US"
 *   "sr-latn-rs"   -> "sr_Latn_RS"
 *   "zh-hant-hk"   -> "zh_Hant_HK"
 */
final class Locale
{
    /**
     * Normalize a locale string.
     */
    public static function normalize(string $locale): string
    {
        $locale = str_replace('-', '_', trim($locale));
        if ($locale === '') {
            return '';
        }

        $parts = explode('_', $locale);
        if ($parts === []) {
            return '';
        }

        // language: lowercase
        $parts[0] = strtolower($parts[0]);

        // script (4 alpha) -> Titlecase, region (2 alpha / 3 digit) -> UPPER
        for ($i = 1, $n = count($parts); $i < $n; $i++) {
            $part = $parts[$i];
            if ($part === '') {
                continue;
            }
            if (preg_match('/^[A-Za-z]{4}$/', $part)) {
                $parts[$i] = ucfirst(strtolower($part));     // script
            } elseif (preg_match('/^([A-Za-z]{2}|\d{3})$/', $part)) {
                $parts[$i] = strtoupper($part);              // region
            }
            // variants stay as-is
        }

        return implode('_', $parts);
    }

    /**
     * Return the language part (e.g., "en_US" -> "en").
     */
    public static function language(string $locale): string
    {
        $normalized = self::normalize($locale);
        if ($normalized === '') {
            return '';
        }
        return strtolower(explode('_', $normalized, 2)[0]);
    }

    /**
     * Convert a normalized locale to BCP-47 form ("en_US" -> "en-US").
     */
    public static function bcp47(string $locale): string
    {
        return str_replace('_', '-', self::normalize($locale));
    }

    /**
     * Candidate locale chain, most specific first.
     *
     * "fr_CA"     => ["fr_CA", "fr"]
     * "sr_Latn_RS"=> ["sr_Latn_RS", "sr_Latn", "sr"]
     * "zh_Hant_HK"=> ["zh_Hant_HK", "zh_Hant", "zh"]
     *
     * @return string[]
     */
    public static function candidates(string $locale): array
    {
        $normalized = self::normalize($locale);
        if ($normalized === '') {
            return [];
        }

        $parts = explode('_', $normalized);
        $candidates = [];

        while ($parts !== []) {
            $candidates[] = implode('_', $parts);
            array_pop($parts);
        }

        return $candidates;
    }
}