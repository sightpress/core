<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Cache;

use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Cache\CacheMigrations;
use SightPress\Core\Cache\CacheModule;
use SightPress\Core\Cache\CachePools;
use SightPress\Core\Cache\Command\ClearPageCacheCommand;
use SightPress\Core\Cache\PruneCacheJob;
use SightPress\Core\Cache\PurgeOnChange;
use SightPress\Core\Http\RateLimit\RateLimiters;
use SightPress\Core\Module\CoreModules;
use SightPress\Core\Module\ModuleLoader;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Module\ModuleSelection;
use SightPress\Core\Site\Contract\ScheduleDue;
use SightPress\Core\Tenant\TenantCache;
use SightPress\Core\Tests\Support\ArrayContainer;
use SightPress\Core\Tests\Support\MemoryRateLimitStore;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TemporaryDirectory;
use SightPress\Module\Event\SettingsChanged;

#[CoversClass(CacheModule::class)]
#[CoversClass(CacheMigrations::class)]
#[CoversClass(PruneCacheJob::class)]
#[UsesNamespace('SightPress\Core')]
final class CacheModuleTest extends TestCase
{
    public function testIsRequiredAndRegistersItsPurgesScreenCommandAndTable(): void
    {
        $module = new CacheModule();
        $registry = ModuleRegistry::register(new ModuleLoader('0.7.0')->catalogue(CoreModules::candidates())->resolve(new ModuleSelection()));

        self::assertSame(['cache', true, ['site', 'rbac']], [$module->manifest()->id, $module->manifest()->required, array_map(static fn ($r) => $r->moduleId, $module->manifest()->requires)]);
        $listeners = array_map(static fn ($l) => [$l->item->event, $l->item->listener], array_values(array_filter($registry->listeners(), static fn ($l) => $l->module === 'cache')));
        self::assertContains([SettingsChanged::class, PurgeOnChange::class], $listeners);
        self::assertContains([ScheduleDue::class, PruneCacheJob::class], $listeners);
        self::assertCount(count(PurgeOnChange::EVENTS) + 1, $listeners);
        $routes = array_values(array_filter($registry->routes(), static fn ($r) => $r->module === 'cache'));
        self::assertSame([['/admin/settings/performance', ['GET', 'POST'], false]], array_map(static fn ($r) => [$r->item->path, $r->item->methods, $r->item->cacheable], $routes));
        self::assertContains(ClearPageCacheCommand::class, array_map(static fn ($c) => $c->item, array_values(array_filter($registry->commands(), static fn ($c) => $c->module === 'cache'))));
        $migrations = new CacheMigrations();
        self::assertSame(['SightPress\Core\Cache\Migrations', dirname(__DIR__, 3) . '/src/Cache/Migrations'], [$migrations->namespace(), $migrations->directory()]);
    }

    public function testPrunesExpiredEntriesOnceADay(): void
    {
        $directory = new TemporaryDirectory();
        $pools = new CachePools(new TenantCache(store: TenantCache::FILES), $directory->path, new Logger('test'));
        $site = SiteFixture::site();
        $pool = $pools->pool($site, new ArrayContainer(), CachePools::PAGE);
        $pool->save($pool->getItem('old')->set('x')->expiresAt(new \DateTimeImmutable('-1 minute')));
        $job = new PruneCacheJob($pools);
        $store = new MemoryRateLimitStore();
        $store->hit('sign_in.old', 1, 1, 1);
        $services = new ArrayContainer([RateLimiters::class => new RateLimiters($store, 'secret')]);

        $other = new ScheduleDue($site, $services, new \DateTimeImmutable('2026-12-07 03:16:00'));
        $job($other);
        self::assertNotSame([], $store->counts, 'not pruned at another minute');
        $due = new ScheduleDue($site, $services, new \DateTimeImmutable('2026-12-07 03:17:00'));
        $job($due);

        self::assertSame([], $other->lines());
        self::assertSame(['Removed the expired entries of the page cache and rate limits of Demo.'], $due->lines());
        self::assertSame([], $store->counts, 'expired rate limit counts are gone');
        $directory->remove();
    }

    public function testPruningAStoreThatCanTPruneDoesNothing(): void
    {
        $pools = new CachePools(new TenantCache(store: TenantCache::REDIS), '/nowhere', new Logger('test'), static fn (): \Redis => throw new \RuntimeException('down'));
        $due = new ScheduleDue(SiteFixture::site(), new ArrayContainer([RateLimiters::class => new RateLimiters(new MemoryRateLimitStore(), 'secret')]), new \DateTimeImmutable('2026-12-07 03:17:00'));

        new PruneCacheJob($pools)($due);

        self::assertCount(1, $due->lines());
    }
}
