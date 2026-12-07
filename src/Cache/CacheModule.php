<?php

declare(strict_types=1);

namespace SightPress\Core\Cache;

use SightPress\Core\Cache\Command\ClearPageCacheCommand;
use SightPress\Core\Cache\Http\PerformanceSettingsHandler;
use SightPress\Core\Rbac\Contract\AdminAccessMiddleware;
use SightPress\Core\Site\Contract\ScheduleDue;
use SightPress\Module\Access\Permission;
use SightPress\Module\Admin\AdminMenuItem;
use SightPress\Module\Event\LocaleRemoved;
use SightPress\Module\Event\MediaChanged;
use SightPress\Module\Event\MediaDeleted;
use SightPress\Module\Event\MenuChanged;
use SightPress\Module\Event\PageMoved;
use SightPress\Module\Event\PagePurged;
use SightPress\Module\Event\PageSaved;
use SightPress\Module\Event\PageTransitioned;
use SightPress\Module\Event\RedirectChanged;
use SightPress\Module\Event\RevisionRestored;
use SightPress\Module\Event\SettingsChanged;
use SightPress\Module\Event\SiteModuleChanged;
use SightPress\Module\Event\ThemeApplied;
use SightPress\Module\Event\ThemeColoursChanged;
use SightPress\Module\Event\TranslationPublished;
use SightPress\Module\ModuleInterface;
use SightPress\Module\ModuleManifest;
use SightPress\Module\ModuleRegistrar;
use SightPress\Module\ModuleRequirement;
use SightPress\Module\Routing\Route;

/**
 * Performance (H-2.1, ADR-0096): the page cache's purges when menus, settings, themes and the like change
 * ({@see PurgeOnChange}; pages purge for themselves), its table of
 * tag versions, *Site settings → Performance* with *Clear the page cache*, `site:cache:clear` and a daily prune. The
 * cache itself runs in the kernel ({@see PageCacheMiddleware}) and its contracts for modules are in the site
 * container (MI-0.7). Always on.
 */
final class CacheModule implements ModuleInterface
{
    public const string ID = 'cache';

    public function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            self::ID,
            '0.1.0',
            [new ModuleRequirement('site', '^0.1'), new ModuleRequirement('rbac', '^0.1')],
            required: true,
        );
    }

    public function register(ModuleRegistrar $registrar): void
    {
        $services = $registrar->services();
        foreach ([PurgeOnChange::class, PageCacheClearing::class, PerformanceSettingsHandler::class, PruneCacheJob::class] as $class) {
            $services->autowire($class);
        }
        $registrar->migrations()->add(new CacheMigrations());
        foreach (PurgeOnChange::EVENTS as $event) {
            $registrar->subscribers()->listen($event, PurgeOnChange::class);
        }
        $registrar->subscribers()->listen(ScheduleDue::class, PruneCacheJob::class);
        $registrar->commands()->add(ClearPageCacheCommand::class);
        $registrar->routes()->add(new Route('cache.settings', PerformanceSettingsHandler::PATH, PerformanceSettingsHandler::class, ['GET', 'POST'], [AdminAccessMiddleware::class]));
        $registrar->adminMenu()->add(new AdminMenuItem('cache.settings', 'Performance', 'cache.settings', PerformanceSettingsHandler::PERMISSION, 'admin.settings', 50));
        $registrar->permissions()->add(new Permission(PerformanceSettingsHandler::PERMISSION, 'Manage performance', 'See how pages are kept ready and clear the page cache.', ['admin']));
        $registrar->views()->add(self::ID, dirname(__DIR__, 2) . '/resources/views/cache');
    }
}
