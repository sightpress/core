<?php

declare(strict_types=1);

namespace SightPress\Core\Tenant;

use InvalidArgumentException;
use Locale;

/**
 * Which of a site's languages to show someone who asked for another one (ADR-0007): the exact locale, then its
 * parent region (`es-MX` → `es-419`, Latin America), then the language without its region (`pt-BR` → `pt`), then the
 * same language in another region, its main country first (`pt-PT`), then the site's default (ADR-0090). A script is part of the language: `zh-Hant-TW` falls back to `zh-Hant` and `zh-Hant-HK`, never to
 * Simplified Chinese.
 *
 * Also picks a site language from an `Accept-Language` header, the same way, best quality first.
 */
final class LocaleFallback
{
    /** The regions whose wording is closer to another region's than to the language file's: language => parent => regions. */
    private const array PARENTS = [
        'es' => ['419' => ['AR', 'BO', 'BR', 'BZ', 'CL', 'CO', 'CR', 'CU', 'DO', 'EC', 'GT', 'HN', 'MX', 'NI', 'PA', 'PE', 'PR', 'PY', 'SV', 'US', 'UY', 'VE']],
    ];

    /** The country whose wording a language file uses. */
    private const array MAIN = ['en' => 'GB', 'pt' => 'PT', 'es' => 'ES', 'fr' => 'FR', 'de' => 'DE', 'it' => 'IT'];

    /**
     * The site's languages to try, best first; always ends with the default.
     *
     * @param list<string> $available the site's languages
     *
     * @return non-empty-list<string>
     */
    public static function chain(string $requested, array $available, string $default): array
    {
        return array_values(array_unique([...self::matches($requested, $available), $default]));
    }

    /**
     * The site language for an `Accept-Language` header, or null when nothing in it matches one (`*` and unknown
     * languages don't).
     *
     * @param list<string> $available
     */
    public static function negotiate(string $acceptLanguage, array $available): ?string
    {
        $wanted = [];
        foreach (explode(',', $acceptLanguage) as $index => $part) {
            $pieces = array_map(trim(...), explode(';', $part));
            $tag = array_shift($pieces);
            $quality = 1.0;
            foreach ($pieces as $parameter) {
                if (preg_match('/^q\s*=\s*([01](?:\.\d{1,3})?)$/i', $parameter, $match) === 1) {
                    $quality = (float) $match[1];
                }
            }
            if ($tag !== '' && $tag !== '*' && $quality > 0) {
                $wanted[] = [$quality, $index, $tag];
            }
        }
        usort($wanted, static fn (array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
        foreach ($wanted as [, , $tag]) {
            $found = self::matches($tag, $available);
            if ($found !== []) {
                return $found[0];
            }
        }

        return null;
    }

    /**
     * A locale, its parent region and its language, as SightPress writes them: `es-MX`, `es-419`, `es`. Nothing for
     * something that names no language.
     *
     * @return list<string>
     */
    public static function lineage(string $locale): array
    {
        $locale = self::written($locale);
        [$language, $script, $region] = self::parts($locale);
        if ($language === '') {
            return [];
        }
        $lineage = [$locale];
        foreach ($script === null ? self::PARENTS[$language] ?? [] : [] as $parent => $regions) {
            if (in_array($region, $regions, true)) {
                $lineage[] = $language . '-' . $parent;
            }
        }
        $lineage[] = self::language($locale);

        return array_values(array_unique($lineage));
    }

    /**
     * The language of a locale with its script, without the region: `pt-BR` → `pt`, `zh-Hant-TW` → `zh-Hant`.
     */
    public static function language(string $locale): string
    {
        [$language, $script] = self::parts($locale);

        return $language . ($script === null ? '' : '-' . $script);
    }

    public static function hasRegion(string $locale): bool
    {
        return self::parts($locale)[2] !== null;
    }

    /**
     * The available locales in a requested one's language, best first.
     *
     * @param list<string> $available
     *
     * @return list<string>
     */
    public static function matches(string $requested, array $available): array
    {
        $lineage = self::lineage($requested);
        if ($lineage === []) {
            return [];
        }
        $language = self::language($requested);
        $found = array_intersect([...$lineage, $language . '-' . (self::MAIN[$language] ?? '')], $available);
        foreach ($available as $locale) {
            if (self::language($locale) === $language) {
                $found[] = $locale;
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * @return array{string, ?string, ?string} the lower-case language (`''` when there is none), the script and the region
     */
    private static function parts(string $locale): array
    {
        // ICU reads an empty tag as the server's own locale.
        $parts = trim($locale) === '' ? [] : Locale::parseLocale(str_replace('-', '_', trim($locale))) ?? [];
        $language = $parts['language'] ?? '';
        $script = $parts['script'] ?? null;
        $region = $parts['region'] ?? null;

        return [is_string($language) ? strtolower($language) : '', is_string($script) ? $script : null, is_string($region) ? $region : null];
    }

    /**
     * The tag as SightPress writes locales (`pt-br` → `pt-BR`), or as given when it isn't one.
     */
    private static function written(string $tag): string
    {
        try {
            return LocaleCode::normalise($tag);
        } catch (InvalidArgumentException) {
            return trim($tag);
        }
    }
}
