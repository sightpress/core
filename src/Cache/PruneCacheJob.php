<?php

declare(strict_types=1);

namespace SightPress\Core\Cache;

use SightPress\Core\Http\RateLimit\RateLimiters;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Site\Contract\ScheduleDue;
use SightPress\Core\Tenant\Site;
use Symfony\Component\Cache\PruneableInterface;

/**
 * Once a day (at 03:17 UTC, by `schedule:run`), removes the cached pages and read cache entries whose time is up, so
 * addresses visited once, such as a mistyped one that answered "not found", don't stay on disk. Entries that are
 * still valid are kept. Rate limit counts whose time is up go too (ADR-0102). Missing the minute skips a day: nothing
 * goes wrong, the files only wait a little longer.
 */
final readonly class PruneCacheJob
{
    public function __construct(private CachePools $pools)
    {
    }

    public function __invoke(ScheduleDue $event): void
    {
        if ($event->now->format('H:i') !== '03:17') {
            return;
        }
        $site = $event->site;
        foreach ([CachePools::PAGE, CachePools::READ] as $purpose) {
            $pool = $this->pools->pool($site, $event->services, $purpose);
            if ($pool instanceof PruneableInterface) {
                $pool->prune();
            }
        }
        // The site's own counts: its database, Redis or this server's files (ADR-0102).
        Services::get($event->services, RateLimiters::class)->prune();
        $event->report(sprintf('Removed the expired entries of the page cache and rate limits of %s.', $site->name));
    }
}
