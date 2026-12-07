<?php

declare(strict_types=1);

namespace SightPress\Core\Cache;

use Doctrine\DBAL\Connection;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\DoctrineDbalAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\FilesystemTagAwareAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Adapter\RedisTagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\TenantCache;
use Throwable;

/**
 * The tag-aware cache pools of each site, in the store `cache.store` names (ADR-0096): `page` for the page cache,
 * `read` for the read cache of settings, menus and module lookups. A site's pools are built once per process.
 *
 * - `files`: entries and tags in files under the cache folder, on this server only;
 * - `database`: entries in files on each server, tag versions in the site's `cache_tags` table, so a purge on one
 *   server makes every server's entries with that tag stop matching;
 * - `redis`: entries and tags in Redis, keys prefixed with the site's id.
 *
 * A store that can't be reached never breaks a page: the pool becomes one that keeps nothing, and the reason is
 * logged.
 */
final class CachePools
{
    public const string PAGE = 'page';

    public const string READ = 'read';

    /** The tag every entry carries, so the whole site is purged with one tag. */
    public const string SITE_TAG = 'site:all';

    /** The table of tag versions for the `database` store. */
    public const string TAGS_TABLE = 'cache_tags';

    /** @var array<string, TagAwareAdapterInterface> */
    private array $pools = [];

    public function __construct(
        private readonly TenantCache $config,
        private readonly string $cacheDir,
        private readonly LoggerInterface $logger,
        /** @var (\Closure(): \Redis)|null a connection to Redis (tests); null connects to `cache.store`'s server */
        private readonly ?\Closure $redis = null,
    ) {
    }

    /**
     * @param self::PAGE|self::READ $purpose
     */
    public function pool(Site $site, ContainerInterface $container, string $purpose): TagAwareAdapterInterface
    {
        return $this->pools[$site->id . '/' . $purpose] ??= $this->build($site, $container, $purpose);
    }

    /**
     * Our tags (`kind:id`, {@see \SightPress\Module\Cache\CacheTags}) as the store writes them: Symfony Cache
     * reserves the colon, and kinds never contain a dot, so `page:12` becomes `page.12` and no two tags meet.
     *
     * @param list<string> $tags
     *
     * @return list<string>
     */
    public static function tags(array $tags): array
    {
        return array_values(array_unique(array_map(static fn (string $tag): string => str_replace(':', '.', $tag), $tags)));
    }

    /**
     * Forgets the pools built so far, for example when a test changes the store.
     */
    public function reset(): void
    {
        $this->pools = [];
    }

    private function build(Site $site, ContainerInterface $container, string $purpose): TagAwareAdapterInterface
    {
        $directory = $this->cacheDir . '/sites/' . $site->id;
        try {
            return match ($this->config->store) {
                TenantCache::FILES => new FilesystemTagAwareAdapter($purpose, $this->config->ttl, $directory),
                TenantCache::DATABASE => new TagAwareAdapter(
                    new FilesystemAdapter($purpose, $this->config->ttl, $directory),
                    new DoctrineDbalAdapter(Services::get($container, Connection::class), $purpose, 0, ['db_table' => self::TAGS_TABLE]),
                ),
                default => new RedisTagAwareAdapter(
                    $this->redis === null ? $this->connect() : ($this->redis)(),
                    'sp.' . $site->id . '.' . $purpose,
                    $this->config->ttl,
                ),
            };
        } catch (Throwable $exception) {
            $this->logger->error('The {store} cache of site {site} can\'t be used, so nothing is cached: {message}', [
                'store' => $this->config->store,
                'site' => $site->slug,
                'message' => $exception->getMessage(),
            ]);

            return new TagAwareAdapter(new NullAdapter());
        }
    }

    private function connect(): \Redis
    {
        $server = $this->config->redis ?? throw new \LogicException('No Redis server is configured for the cache.');

        return $server->connect();
    }
}
