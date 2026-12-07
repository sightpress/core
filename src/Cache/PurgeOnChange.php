<?php

declare(strict_types=1);

namespace SightPress\Core\Cache;

use SightPress\Module\Cache\PageCachePurger;
use SightPress\Module\Event\LocaleRemoved;
use SightPress\Module\Event\MediaChanged;
use SightPress\Module\Event\MediaDeleted;
use SightPress\Module\Event\MenuChanged;
use SightPress\Module\Event\RedirectChanged;
use SightPress\Module\Event\SettingsChanged;
use SightPress\Module\Event\SiteModuleChanged;
use SightPress\Module\Event\ThemeApplied;
use SightPress\Module\Event\ThemeColoursChanged;

/**
 * Purges the whole site's caches the moment something that shows on every page changes, inside the request that
 * changed it (H-2.1, ADR-0096): menus, settings and the site profile, themes and colours, modules turned on or off,
 * languages, redirects, and media changed or deleted. Pages purge for themselves
 * ({@see \SightPress\Core\Page\PageCachePurge}).
 */
final readonly class PurgeOnChange
{
    /** Events it listens to. */
    public const array EVENTS = [
        MenuChanged::class, SettingsChanged::class, ThemeApplied::class, ThemeColoursChanged::class, SiteModuleChanged::class,
        LocaleRemoved::class, RedirectChanged::class, MediaChanged::class, MediaDeleted::class,
    ];

    public function __construct(private PageCachePurger $purger)
    {
    }

    public function __invoke(object $event): void
    {
        $this->purger->purgeSite();
    }
}
