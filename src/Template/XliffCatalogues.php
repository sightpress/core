<?php

declare(strict_types=1);

namespace SightPress\Core\Template;

use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Component\Translation\TranslatorBagInterface;

/**
 * The XLIFF catalogue files, each read the first time one of its texts is needed and kept apart from the others: which
 * file to look in next is {@see Translations}' business.
 */
final class XliffCatalogues implements TranslatorBagInterface
{
    /** @var array<string, MessageCatalogue> */
    private array $loaded = [];

    /**
     * @param array<string, list<array{string, string}>> $files locale => the domain and path of each of its files
     */
    public function __construct(
        private readonly array $files,
        private readonly XliffLoader $loader = new XliffLoader(),
    ) {
    }

    public function getCatalogue(?string $locale = null): MessageCatalogueInterface
    {
        $locale ??= Translations::SOURCE_LOCALE;
        if (!isset($this->loaded[$locale])) {
            $catalogue = new MessageCatalogue($locale);
            foreach ($this->files[$locale] ?? [] as [$domain, $file]) {
                $catalogue->addCatalogue($this->loader->load($file, $locale, $domain));
            }
            $this->loaded[$locale] = $catalogue;
        }

        return $this->loaded[$locale];
    }

    public function getCatalogues(): array
    {
        return array_values($this->loaded);
    }
}
