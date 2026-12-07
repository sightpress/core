<?php

declare(strict_types=1);

namespace SightPress\Core\Cache;

use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Tenant\Site;
use SightPress\Module\Cache\CacheTags;
use SightPress\Module\Cache\PageCachePurger;
use SightPress\Module\Event\PageCachePurged;

/**
 * Drops pages from one site's page cache, and the read cache entries with the same tags (MI-0.7, H-2.1). In the site
 * container as {@see PageCachePurger}. A purge bumps the tags' versions in the store, so every app server sharing it
 * stops using what it kept (ADR-0096); it happens before the call returns and dispatches {@see PageCachePurged}.
 */
final readonly class SitePageCachePurger implements PageCachePurger
{
    public function __construct(
        private CachePools $pools,
        private Site $site,
        private ContainerInterface $container,
    ) {
    }

    public function purgeTags(string ...$tags): void
    {
        $tags = array_values(array_unique(array_map(CacheTags::checked(...), $tags)));
        if ($tags === []) {
            return;
        }
        $this->invalidate($tags);
        $this->dispatch(new PageCachePurged($tags, false));
    }

    public function purgeSite(): void
    {
        $this->clearSite(null);
    }

    /**
     * Drops the whole site's caches; `$actorId` is the admin who asked on *Settings → Performance* (null for an
     * automatic purge or the command line).
     */
    public function clearSite(?int $actorId): void
    {
        $this->invalidate([CachePools::SITE_TAG]);
        $this->dispatch(new PageCachePurged([], true, $actorId));
    }

    /**
     * @param list<string> $tags
     */
    private function invalidate(array $tags): void
    {
        foreach ([CachePools::PAGE, CachePools::READ] as $purpose) {
            $this->pools->pool($this->site, $this->container, $purpose)->invalidateTags(CachePools::tags($tags));
        }
    }

    private function dispatch(PageCachePurged $event): void
    {
        Services::get($this->container, EventDispatcherInterface::class)->dispatch($event);
    }
}
