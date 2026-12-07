<?php

declare(strict_types=1);

namespace SightPress\Core\Site;

use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Module\Cache\PageCachePurger;
use SightPress\Module\Cache\ReadCache;

/**
 * The site's settings as every service reads them (H-2.1, H-2.3, ADR-0096): all of them are read from the database
 * once into the read cache, so a request reads them with one cache lookup instead of a query per setting. A write that
 * changes a value goes to the database, drops the cached settings and purges the page cache, whoever writes it (a
 * screen, a command, a job), so a write then a read never sees the old value and no page shows it either.
 */
final class CachedSiteSettings implements SiteSettings
{
    private const string MODULE = 'site';

    private const string KEY = 'settings';

    /** @var array<string, string>|null what this request has read */
    private ?array $all = null;

    public function __construct(
        private readonly DbalSiteSettings $stored,
        private readonly ReadCache $cache,
        private readonly PageCachePurger $purger,
    ) {
    }

    public function get(string $key): ?string
    {
        return $this->all()[$key] ?? null;
    }

    public function set(string $key, string $value): void
    {
        if ($this->get($key) === $value) {
            return;
        }
        $this->stored->set($key, $value);
        $this->all = null;
        $this->cache->delete(self::MODULE, self::KEY);
        $this->purger->purgeSite();
    }

    /**
     * @return array<string, string>
     */
    private function all(): array
    {
        return $this->all ??= $this->cache->get(self::MODULE, self::KEY, $this->stored->all(...));
    }
}
