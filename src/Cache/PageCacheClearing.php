<?php

declare(strict_types=1);

namespace SightPress\Core\Cache;

use SightPress\Module\Audit\AuditRecord;
use SightPress\Module\Audit\AuditTrail;

/**
 * Clearing a site's caches by hand, from *Settings → Performance* or `site:cache:clear`: the whole site is purged and
 * the audit log says who did it (nobody, for the command line). Automatic purges aren't recorded one by one: the
 * change that caused them already is.
 */
final readonly class PageCacheClearing
{
    public function __construct(
        private SitePageCachePurger $purger,
        private AuditTrail $audit,
    ) {
    }

    public function clear(?int $actorId): void
    {
        $this->purger->clearSite($actorId);
        $this->audit->record(new AuditRecord('cache.cleared', 'Cleared the page cache.', $actorId, 'site', null, ['via' => $actorId === null ? 'cli' : 'admin']));
    }
}
