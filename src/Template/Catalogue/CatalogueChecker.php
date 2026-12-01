<?php

declare(strict_types=1);

namespace SightPress\Core\Template\Catalogue;

use MessageFormatter;
use SightPress\Core\Template\Translations;
use SightPress\Core\Tenant\LocaleFallback;

/**
 * Checks a folder of catalogues (ADR-0090): the language files have every text, the region files only texts that differ
 * from what the region would get without them, and every translation keeps its text's values, choices and tags.
 */
final readonly class CatalogueChecker
{
    public function check(string $folder): CatalogueCheck
    {
        $problems = [];
        $domains = [];
        $found = glob(rtrim($folder, '/') . '/*.*.xlf');
        foreach ($found === false ? [] : $found as $path) {
            $file = CatalogueFile::read($path);
            if ($file === null) {
                $problems[] = sprintf('%s: not valid XML.', basename($path));

                continue;
            }
            $domains[$file->domain][$file->locale] = $file;
        }
        if ($domains === [] && $problems === []) {
            $problems[] = sprintf('There are no catalogues (<domain>.<locale>.xlf) in %s.', $folder);
        }
        $files = [];
        $offered = Translations::offered($folder);
        foreach ($domains as $domain => $catalogues) {
            $source = $catalogues['en'] ?? $catalogues[Translations::SOURCE_LOCALE] ?? null;
            if ($source === null) {
                $problems[] = sprintf('%1$s.en.xlf is missing: the English file has every text of "%1$s".', $domain);

                continue;
            }
            foreach ($catalogues as $file) {
                $base = LocaleFallback::language($file->locale);
                $overrides = $file->locale !== $base && isset($catalogues[$base]);
                $problems = [...$problems, ...$this->problems($file, $source, $overrides ? $catalogues : null)];
                // The English file is where the texts come from: there is nothing to review.
                $reviewed = $file === $source ? count($file->texts) : count($file->final);
                $choices = $offered !== null && $file->locale === $base ? array_map(LocaleFallback::language(...), $offered) : $offered;
                $files[] = new CatalogueStatus(basename($file->path), count($file->texts), $reviewed, $choices === null || in_array($file->locale, $choices, true));
            }
        }
        foreach ($offered ?? [] as $locale) {
            if (!is_file(rtrim($folder, '/') . '/messages.' . $locale . '.xlf')) {
                $problems[] = sprintf('%s offers %s, which has no file.', Translations::OFFERED, $locale);
            }
        }

        return new CatalogueCheck($files, $problems);
    }

    /**
     * @param array<string, CatalogueFile>|null $catalogues the domain's files when this one only overrides some texts;
     *                                                      null when it must have all of them
     *
     * @return list<string>
     */
    private function problems(CatalogueFile $file, CatalogueFile $source, ?array $catalogues): array
    {
        $name = basename($file->path);
        $problems = array_map(static fn (string $text): string => sprintf('%s: "%s" is in it more than once.', $name, $text), $file->duplicates);
        if ($file->target !== $file->locale) {
            $problems[] = sprintf('%s: its trgLang is "%s"; it must be "%s", as in the file\'s name.', $name, $file->target, $file->locale);
        }
        foreach ($catalogues === null ? array_keys($source->texts) : [] as $text) {
            if (($file->texts[$text] ?? '') === '') {
                $problems[] = sprintf('%s: no translation of "%s".', $name, $text);
            }
        }
        foreach ($file->texts as $text => $translation) {
            $text = (string) $text;
            if (!isset($source->texts[$text])) {
                $problems[] = sprintf('%s: translates "%s", which isn\'t in %s.', $name, $text, basename($source->path));
            } elseif ($translation === '') {
                // Said above for a file that must have every text.
                $problems = [...$problems, ...($catalogues === null ? [] : [sprintf('%s: "%s" has no text; leave it out instead.', $name, $text)])];
            } elseif ($catalogues !== null && $translation === $this->inherited($text, $file->locale, $catalogues)) {
                $problems[] = sprintf('%s: "%s" is the same as without this file; leave it out.', $name, $text);
            } elseif (MessageShape::of($translation) !== MessageShape::of($text)) {
                $problems[] = sprintf('%s: the translation of "%s" has other placeholders, choices or tags: "%s".', $name, $text, $translation);
            } elseif (preg_match('/\{\w+,/', $text) === 1 && MessageFormatter::create(str_replace('-', '_', $file->locale), $translation) === null) {
                $problems[] = sprintf('%s: the translation of "%s" can\'t be read as a message: "%s".', $name, $text, $translation);
            }
        }

        return $problems;
    }

    /**
     * What a region shows for a text without a file of its own.
     *
     * @param array<string, CatalogueFile> $catalogues
     */
    private function inherited(string $text, string $locale, array $catalogues): string
    {
        foreach (array_slice(LocaleFallback::lineage($locale), 1) as $parent) {
            $translation = ($catalogues[$parent] ?? null)->texts[$text] ?? '';
            if ($translation !== '') {
                return $translation;
            }
        }

        return $text;
    }
}
