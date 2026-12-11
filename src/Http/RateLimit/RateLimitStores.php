<?php

declare(strict_types=1);

namespace SightPress\Core\Http\RateLimit;

use Closure;
use Doctrine\DBAL\Connection;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Redis;
use SensitiveParameter;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\TenantCache;
use SightPress\Core\Tenant\TenantConfig;

/**
 * Picks each site's {@see RateLimitStore} (ADR-0102, gap 4): rate limits follow `cache.store`, which follows
 * `session.store`, so an operator who shares sign-ins between servers shares the limits too.
 *
 * - `files`: files in the cache folder, per site, on this server only;
 * - `database`: the site's `rate_limit` table;
 * - `redis`: Redis (`CACHE_REDIS_DSN`, else `SESSION_REDIS_DSN`), keys prefixed with the site's id.
 *
 * A shared store that fails falls back to this server's files ({@see FallbackRateLimitStore}).
 */
final readonly class RateLimitStores
{
    /** Without `APP_SECRET`, the key of the hashes is kept in this file in the cache folder. */
    public const string KEY_FILE = 'rate-limits/key';

    /**
     * @param (Closure(): Redis)|null $redis a connection to Redis (tests); null connects to `cache.store`'s server
     */
    public function __construct(
        private TenantConfig $config,
        private LoggerInterface $logger,
        private ?Closure $redis = null,
    ) {
    }

    /**
     * @param ContainerInterface $container the site's container
     */
    public function forSite(Site $site, ContainerInterface $container): RateLimitStore
    {
        $files = new FileRateLimitStore($this->config->cacheDir . '/rate-limits/' . $site->id);
        $cache = $this->config->cache;

        return match ($cache->store) {
            TenantCache::FILES => $files,
            TenantCache::DATABASE => new FallbackRateLimitStore(new DatabaseRateLimitStore(Services::get($container, Connection::class)), $files, $this->logger),
            default => new FallbackRateLimitStore(new RedisRateLimitStore(
                $this->redis ?? static fn (): Redis => ($cache->redis ?? throw new \LogicException('No Redis server is configured for the cache.'))->connect(),
                'sp.' . $site->id . '.rate.',
                $cache->redis?->address() ?? 'Redis',
            ), $files, $this->logger),
        };
    }

    /**
     * Where the counts are kept, in plain words, for `system:check`.
     */
    public function describe(): string
    {
        return match ($this->config->cache->store) {
            TenantCache::FILES => sprintf('Rate limits are counted in files in %s, which works on one server only.', $this->config->cacheDir . '/rate-limits'),
            TenantCache::DATABASE => 'Rate limits are counted in each site\'s database, shared by every server.',
            default => sprintf('Rate limits are counted in Redis at %s, shared by every server.', $this->config->cache->redis?->address() ?? 'an unknown address'),
        } . ($this->config->secret === null ? ' Without APP_SECRET each server keeps its own key, so the counts aren\'t shared: set APP_SECRET.' : '');
    }

    /**
     * For a request that belongs to no site.
     */
    public function tenant(): RateLimitStore
    {
        return new FileRateLimitStore($this->config->cacheDir . '/rate-limits/tenant');
    }

    /**
     * The key of the hashes: `APP_SECRET`, or else a random key made once and kept in the cache folder, so the
     * hashes can't be reversed by anyone who knows SightPress (a fixed fallback could be). Without `APP_SECRET` every
     * server makes its own key, so shared limits need `APP_SECRET` (as sign-ins do).
     */
    public function secret(): string
    {
        return $this->config->secret ?? self::storedKey($this->config->cacheDir . '/' . self::KEY_FILE);
    }

    private static function storedKey(#[SensitiveParameter] string $path): string
    {
        $stored = is_file($path) ? trim((string) file_get_contents($path)) : '';
        if (preg_match('/^[0-9a-f]{64}$/', $stored) === 1) {
            return $stored;
        }
        if (!is_dir(dirname($path))) {
            @mkdir(dirname($path), 0o775, true);
        }
        $key = bin2hex(random_bytes(32));
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            // Another request made it first, or the folder can't be written to: use theirs, or this one for now.
            $theirs = is_file($path) ? trim((string) file_get_contents($path)) : '';

            return preg_match('/^[0-9a-f]{64}$/', $theirs) === 1 ? $theirs : $key;
        }
        fwrite($handle, $key);
        fclose($handle);
        @chmod($path, 0o600);

        return $key;
    }
}
