<?php

declare(strict_types=1);

namespace SightPress\Core\Template;

use SightPress\Core\Tenant\Site;

/**
 * The format locale (D54): the one locale dates, times, calendar names and numbers are written in.
 *
 * | Where                                                   | More than one locale    | Only one               |
 * |---------------------------------------------------------|-------------------------|------------------------|
 * | Public pages, search, Markdown, the contact form's copy | the page's locale       | the site's default     |
 * | Admin, account pages, emails and texts to a person      | their admin language    | en-GB (the only one)   |
 * | CLI, logs, CSV, JSON-LD, sitemaps, `<time datetime>`    | ISO 8601, never this    | ISO 8601, never this   |
 *
 * A page's locale is the same for every visitor, so cached pages never vary by who reads them. A person's admin
 * language is the region of it the admin is offered in ({@see Translations::catalogueLocale()}): someone who chose
 * `de-CH` before it is offered gets `en-GB`, like the text around the date. Money never follows the format locale:
 * {@see Format\CurrencyFormats}.
 */
final readonly class FormatLocale
{
    public function __construct(private ?Translations $translations = null)
    {
    }

    /**
     * The format locale for whoever is looking: the page's locale for a page viewer ({@see Viewer::forPage()}),
     * otherwise the admin language the person gets.
     *
     * @return non-empty-string
     */
    public function of(Viewer $viewer): string
    {
        if ($viewer->page || $this->translations === null) {
            return $viewer->locale;
        }
        $locale = $this->translations->catalogueLocale($viewer->locale);

        return $locale === '' ? Translations::SOURCE_LOCALE : $locale;
    }

    /**
     * The format locale of a public page: its own locale when the site has more than one, otherwise the default.
     *
     * @return non-empty-string
     */
    public static function ofPage(Site $site, ?string $pageLocale): string
    {
        return $pageLocale !== null && $pageLocale !== '' && count($site->locales) > 1 && in_array($pageLocale, $site->locales, true)
            ? $pageLocale
            : $site->defaultLocale;
    }
}
