<?php

declare(strict_types=1);

namespace SightPress\Core\Site\Contract;

use SightPress\Core\Tenant\Site;
use SightPress\Module\Site\SiteLanguages as ModuleSiteLanguages;

/**
 * The site's languages for modules (module-interface 0.6, ADR-0080), read from the site as its admins last set them.
 * {@see isMultilingual()} is the same check core's own screens use ({@see Site::isMultilingual()}): with one language,
 * a module hides its language switchers, columns, filters and translation actions.
 */
final readonly class SiteLanguageList implements ModuleSiteLanguages
{
    public function __construct(private Site $site)
    {
    }

    public function isMultilingual(): bool
    {
        return $this->site->isMultilingual();
    }

    public function locales(): array
    {
        return array_values(array_unique([$this->site->defaultLocale, ...$this->site->locales]));
    }

    public function default(): string
    {
        return $this->site->defaultLocale;
    }
}
