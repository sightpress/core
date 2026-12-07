<?php

declare(strict_types=1);

namespace SightPress\Core\Tenant;

use SensitiveParameter;
use SightPress\Core\Http\Csrf\FormTokens;

/**
 * Where and for how long sites keep their caches (H-2.1, ADR-0096), from `cache` in `config/tenant.php`:
 *
 * ```php
 * 'cache' => [
 *     'enabled' => true,          // the page cache; the read cache of settings and menus is always on
 *     'store' => 'database',      // files, database or redis; by default the same as session.store
 *     'ttl' => 3600,              // seconds a cached page is kept at most (it is purged at once when it changes)
 *     'shared_max_age' => 0,      // seconds a CDN in front of the site may keep a page; 0 when there is none
 * ],
 * ```
 *
 * `files` keeps everything on this server only, so it suits a single host; `database` keeps the cached pages in
 * files on each server and what was purged in the site's database, so every server sees a purge; `redis` keeps both
 * in Redis (`CACHE_REDIS_DSN`, else `SESSION_REDIS_DSN`). Checked at boot.
 */
final readonly class TenantCache
{
    public const string FILES = 'files';

    public const string DATABASE = 'database';

    public const string REDIS = 'redis';

    public const int DEFAULT_TTL = 3600;

    public const int MIN_TTL = 60;

    /** Half the life of a contact form's token, so a page cached at the end of its life still posts (gap 6). */
    public const int MAX_TTL = FormTokens::LIFETIME / 2;

    /** A CDN may lag behind by this much at most. */
    public const int MAX_SHARED_MAX_AGE = 3600;

    /**
     * @param self::FILES|self::DATABASE|self::REDIS $store
     * @param int<self::MIN_TTL, self::MAX_TTL>      $ttl
     * @param int<0, self::MAX_SHARED_MAX_AGE>        $sharedMaxAge
     */
    public function __construct(
        public bool $enabled = true,
        public string $store = self::DATABASE,
        public int $ttl = self::DEFAULT_TTL,
        public int $sharedMaxAge = 0,
        #[SensitiveParameter] public ?RedisServer $redis = null,
    ) {
    }

    /**
     * @param array<mixed>          $section      `cache`
     * @param string                $sessionStore `session.store`, which the store follows when it isn't given
     * @param array<string, string> $environment
     * @param bool|null             $redis        whether PHP's redis extension is installed (null: look)
     *
     * @throws TenantConfigException
     */
    public static function fromArray(array $section, string $sessionStore, array $environment = [], ?bool $redis = null): self
    {
        $unknown = array_diff(array_map(strval(...), array_keys($section)), ['enabled', 'store', 'ttl', 'shared_max_age']);
        if ($unknown !== []) {
            throw new TenantConfigException(sprintf('Tenant setting "cache.%s" is not known: use enabled, store, ttl or shared_max_age.', reset($unknown)));
        }
        $enabled = $section['enabled'] ?? true;
        if (!is_bool($enabled)) {
            throw new TenantConfigException('Tenant setting "cache.enabled" must be true or false.');
        }
        $store = $section['store'] ?? (in_array($sessionStore, [self::FILES, self::REDIS], true) ? $sessionStore : self::DATABASE);
        if (!in_array($store, [self::FILES, self::DATABASE, self::REDIS], true)) {
            throw new TenantConfigException(sprintf('Tenant setting "cache.store" must be "files", "database" or "redis" ("%s" is none of these).', is_scalar($store) ? $store : get_debug_type($store)));
        }
        /** @var int<self::MIN_TTL, self::MAX_TTL> $ttl checked by seconds() */
        $ttl = self::seconds($section, 'ttl', self::DEFAULT_TTL, self::MIN_TTL, self::MAX_TTL);
        /** @var int<0, self::MAX_SHARED_MAX_AGE> $shared checked by seconds() */
        $shared = self::seconds($section, 'shared_max_age', 0, 0, self::MAX_SHARED_MAX_AGE);

        $server = null;
        if ($store === self::REDIS) {
            if (!($redis ?? RedisServer::available())) {
                throw new TenantConfigException('Tenant setting "cache.store" is "redis", but PHP\'s redis extension is not installed. Install it (pecl install redis) or choose "database".');
            }
            $dsn = trim($environment['CACHE_REDIS_DSN'] ?? '');
            $dsn = $dsn !== '' ? $dsn : trim($environment['SESSION_REDIS_DSN'] ?? '');
            if ($dsn === '') {
                throw new TenantConfigException('Tenant setting "cache.store" is "redis", but neither CACHE_REDIS_DSN nor SESSION_REDIS_DSN is set. Set one to the Redis server, for example redis://redis:6379.');
            }
            $server = RedisServer::fromDsn($dsn);
        }

        return new self($enabled, $store, $ttl, $shared, $server);
    }

    /**
     * The `Cache-Control` of a page anyone may get: browsers ask again every time (and get a cheap 304 when nothing
     * changed); a CDN, when there is one, may keep it for `shared_max_age` seconds.
     */
    public function publicCacheControl(): string
    {
        return 'public, max-age=0, must-revalidate' . ($this->sharedMaxAge > 0 ? ', s-maxage=' . $this->sharedMaxAge : '');
    }

    /**
     * @param array<mixed> $section
     */
    private static function seconds(array $section, string $key, int $default, int $min, int $max): int
    {
        $value = $section[$key] ?? $default;
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new TenantConfigException(sprintf('Tenant setting "cache.%s" must be a whole number of seconds from %d to %d.', $key, $min, $max));
        }

        return $value;
    }
}
