<?php

declare(strict_types=1);

namespace SightPress\Core\Cache;

use Psr\Container\ContainerInterface;
use SightPress\Core\Tenant\Site;
use SightPress\Module\Cache\CacheTags;
use SightPress\Module\Cache\ReadCache;
use SightPress\Module\Exception\InvalidValueException;

/**
 * The read cache of one site (MI-0.7, H-2.3): answers that are read on many requests and change rarely, kept in the
 * site's `read` pool ({@see CachePools}) per module. Every entry carries the site's tag and its module's, so a
 * whole-site purge or the module's own drops it. When the store can't be used, every call computes the value (Symfony
 * Cache logs why).
 */
final readonly class SiteReadCache implements ReadCache
{
    private const string KEY = '/^[A-Za-z0-9._-]{1,100}$/';

    public function __construct(
        private CachePools $pools,
        private Site $site,
        private ContainerInterface $container,
    ) {
    }

    public function get(string $module, string $key, callable $compute, array $tags = [], ?int $ttl = null): mixed
    {
        $id = $this->id($module, $key);
        if ($ttl !== null && $ttl < 1) {
            throw new InvalidValueException(sprintf('Time to keep "%s" must be at least one second (%d).', $key, $ttl));
        }
        $checked = [CachePools::SITE_TAG, CacheTags::module($module)];
        foreach ($tags as $tag) {
            $checked[] = CacheTags::checked($tag);
        }
        $pool = $this->pools->pool($this->site, $this->container, CachePools::READ);
        $item = $pool->getItem($id);
        if ($item->isHit()) {
            return $item->get();
        }
        $value = $compute();
        $pool->save($item->set($value)->expiresAfter($ttl)->tag(CachePools::tags($checked)));

        return $value;
    }

    public function delete(string $module, string ...$keys): void
    {
        $ids = array_map(fn (string $key): string => $this->id($module, $key), $keys);
        $this->pools->pool($this->site, $this->container, CachePools::READ)->deleteItems($ids);
    }

    public function clear(string $module): void
    {
        $this->pools->pool($this->site, $this->container, CachePools::READ)->invalidateTags(CachePools::tags([CacheTags::module($module)]));
    }

    private function id(string $module, string $key): string
    {
        CacheTags::module($module);
        if (preg_match(self::KEY, $key) !== 1) {
            throw new InvalidValueException(sprintf('Read cache key is not valid ("%s"): use letters, digits, ".", "_" and "-".', $key));
        }

        return $module . '|' . $key;
    }

}
