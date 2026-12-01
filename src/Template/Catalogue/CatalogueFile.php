<?php

declare(strict_types=1);

namespace SightPress\Core\Template\Catalogue;

use SightPress\Core\Template\XliffLoader;

/**
 * One catalogue file (`<domain>.<locale>.xlf`) as a translator sees it: every unit with its state, even the ones without
 * a translation, which {@see XliffLoader} leaves out.
 */
final readonly class CatalogueFile
{
    /**
     * @param string                $locale     from the file's name
     * @param string                $target     its `trgLang`
     * @param array<string, string> $texts      source => translation (`''` when there is none)
     * @param list<string>          $final      the sources whose translation a fluent speaker has reviewed
     * @param list<string>          $duplicates the sources written more than once
     */
    private function __construct(
        public string $path,
        public string $domain,
        public string $locale,
        public string $target,
        public array $texts,
        public array $final,
        public array $duplicates,
    ) {
    }

    /**
     * The file, or null when it isn't valid XML.
     */
    public static function read(string $path): ?self
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_file($path, options: LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            return null;
        }
        [$domain, $locale] = explode('.', basename($path, '.xlf'), 2) + ['', ''];
        $texts = [];
        $final = [];
        $duplicates = [];
        $xml->registerXPathNamespace('x', XliffLoader::NAMESPACE);
        $segments = $xml->xpath('//x:unit/x:segment');
        foreach (is_array($segments) ? $segments : [] as $segment) {
            $parts = $segment->children(XliffLoader::NAMESPACE);
            $source = (string) $parts->source;
            $translation = (string) $parts->target;
            if (isset($texts[$source])) {
                $duplicates[] = $source;
            }
            $texts[$source] = $translation;
            if ($translation !== '' && (string) ($segment->attributes()['state'] ?? '') === 'final') {
                $final[] = $source;
            }
        }

        return new self($path, $domain, $locale, (string) ($xml->attributes()['trgLang'] ?? ''), $texts, $final, $duplicates);
    }
}
