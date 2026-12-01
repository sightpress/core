<?php

declare(strict_types=1);

namespace SightPress\Core\Template;

use SightPress\Core\Tenant\LocaleCode;
use SightPress\Core\Tenant\LocaleFallback;

/**
 * Languages to choose from in a select, each named in its own language. Once a language has more than one region the
 * list is long, so the regions are grouped under their language ("English", "Español").
 */
final class LanguageChoices
{
    /**
     * @param list<string> $locales
     *
     * @return array<string, string|array<string, string>> locale => name, or a language's name => its locales
     */
    public static function of(array $locales): array
    {
        $languages = [];
        foreach ($locales as $locale) {
            $languages[LocaleFallback::language($locale)][$locale] = LocaleCode::ownName($locale);
        }
        if (max([0, ...array_map(count(...), array_values($languages))]) < 2) {
            return array_merge(...array_values($languages));
        }
        $choices = [];
        foreach ($languages as $language => $names) {
            $choices[LocaleCode::ownName($language)] = $names;
        }

        return $choices;
    }
}
