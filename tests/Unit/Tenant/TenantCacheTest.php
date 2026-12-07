<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Tenant;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Tenant\RedisServer;
use SightPress\Core\Tenant\TenantCache;
use SightPress\Core\Tenant\TenantConfigException;

#[CoversClass(TenantCache::class)]
#[UsesClass(RedisServer::class)]
final class TenantCacheTest extends TestCase
{
    public function testDefaultsToOnForAnHourInTheStoreOfTheSessions(): void
    {
        $cache = TenantCache::fromArray([], 'database');

        self::assertSame([true, 'database', 3600, 0, null], [$cache->enabled, $cache->store, $cache->ttl, $cache->sharedMaxAge, $cache->redis]);
        self::assertEquals(new TenantCache(), $cache);
        self::assertSame('files', TenantCache::fromArray([], 'files')->store);
        self::assertSame('database', TenantCache::fromArray([], 'Acme\\SessionStore')->store, 'a session store of its own: the database');
    }

    public function testRedisFollowsTheSessionsAndTakesItsOwnServerFirst(): void
    {
        $sessions = TenantCache::fromArray([], 'redis', ['SESSION_REDIS_DSN' => 'redis://sessions:6379'], true);
        $own = TenantCache::fromArray(['store' => 'redis'], 'files', ['CACHE_REDIS_DSN' => ' redis://cache:6380 ', 'SESSION_REDIS_DSN' => 'redis://sessions:6379'], true);

        self::assertSame(['redis', 'sessions', 6379], [$sessions->store, $sessions->redis?->host, $sessions->redis?->port]);
        self::assertSame(['cache', 6380], [$own->redis?->host, $own->redis?->port]);
    }

    public function testReadsEverySetting(): void
    {
        $cache = TenantCache::fromArray(['enabled' => false, 'store' => 'files', 'ttl' => 60, 'shared_max_age' => 120], 'database');

        self::assertSame([false, 'files', 60, 120], [$cache->enabled, $cache->store, $cache->ttl, $cache->sharedMaxAge]);
        self::assertSame(45_000, TenantCache::fromArray(['ttl' => 45_000], 'database')->ttl);
    }

    public function testBrowsersRevalidateAndACdnWaitsOnlyWhenThereIsOne(): void
    {
        self::assertSame('public, max-age=0, must-revalidate', new TenantCache()->publicCacheControl());
        self::assertSame('public, max-age=0, must-revalidate, s-maxage=60', new TenantCache(sharedMaxAge: 60)->publicCacheControl());
    }

    /**
     * @return iterable<string, array{array<mixed>, string, array<string, string>, bool, string}>
     */
    public static function invalid(): iterable
    {
        yield 'unknown key' => [['size' => 1], 'database', [], true, 'Tenant setting "cache.size" is not known'];
        yield 'enabled not a boolean' => [['enabled' => 'yes'], 'database', [], true, 'Tenant setting "cache.enabled" must be true or false.'];
        yield 'unknown store' => [['store' => 'memcached'], 'database', [], true, 'Tenant setting "cache.store" must be "files", "database" or "redis" ("memcached" is none of these).'];
        yield 'store not a string' => [['store' => ['files']], 'database', [], true, '("array" is none of these)'];
        yield 'ttl too short' => [['ttl' => 59], 'database', [], true, 'Tenant setting "cache.ttl" must be a whole number of seconds from 60 to 45000.'];
        yield 'ttl longer than half a form token' => [['ttl' => 45_001], 'database', [], true, 'from 60 to 45000'];
        yield 'ttl not a number' => [['ttl' => '3600'], 'database', [], true, 'from 60 to 45000'];
        yield 'shared max age too long' => [['shared_max_age' => 3601], 'database', [], true, 'Tenant setting "cache.shared_max_age" must be a whole number of seconds from 0 to 3600.'];
        yield 'redis without the extension' => [['store' => 'redis'], 'database', ['CACHE_REDIS_DSN' => 'redis://r'], false, 'PHP\'s redis extension is not installed'];
        yield 'redis without a server' => [['store' => 'redis'], 'database', ['CACHE_REDIS_DSN' => ' '], true, 'neither CACHE_REDIS_DSN nor SESSION_REDIS_DSN is set'];
    }

    /**
     * @param array<mixed>          $section
     * @param array<string, string> $environment
     */
    #[DataProvider('invalid')]
    public function testRefusesWhatCanTBeUsed(array $section, string $sessions, array $environment, bool $redis, string $message): void
    {
        $this->expectException(TenantConfigException::class);
        $this->expectExceptionMessage($message);

        TenantCache::fromArray($section, $sessions, $environment, $redis);
    }

    public function testLooksForTheRedisExtensionItself(): void
    {
        if (RedisServer::available()) {
            self::assertSame('redis', TenantCache::fromArray(['store' => 'redis'], 'files', ['CACHE_REDIS_DSN' => 'redis://r'])->store);
        } else {
            $this->expectException(TenantConfigException::class);
            TenantCache::fromArray(['store' => 'redis'], 'files', ['CACHE_REDIS_DSN' => 'redis://r']);
        }
    }
}
