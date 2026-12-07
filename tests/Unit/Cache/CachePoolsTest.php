<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Cache;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Cache\CachePools;
use SightPress\Core\Tenant\RedisServer;
use SightPress\Core\Tenant\TenantCache;
use SightPress\Core\Tests\Support\ArrayContainer;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TemporaryDirectory;
use Symfony\Component\Cache\Adapter\FilesystemTagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

#[CoversClass(CachePools::class)]
#[UsesNamespace('SightPress\Core\Tenant')]
#[UsesNamespace('SightPress\Core\Infrastructure')]
final class CachePoolsTest extends TestCase
{
    private TemporaryDirectory $directory;

    protected function setUp(): void
    {
        $this->directory = new TemporaryDirectory();
    }

    protected function tearDown(): void
    {
        $this->directory->remove();
    }

    public function testFilesKeepEverythingOnThisServerPerSiteAndPurpose(): void
    {
        $pools = new CachePools(new TenantCache(store: TenantCache::FILES), $this->directory->path, new Logger('test'));
        $site = SiteFixture::site();
        $page = $pools->pool($site, new ArrayContainer(), CachePools::PAGE);

        self::assertInstanceOf(FilesystemTagAwareAdapter::class, $page);
        self::assertSame($page, $pools->pool($site, new ArrayContainer(), CachePools::PAGE));
        self::assertNotSame($page, $pools->pool($site, new ArrayContainer(), CachePools::READ));
        $page->save($page->getItem('a')->set('kept')->tag(CachePools::tags([CachePools::SITE_TAG])));
        self::assertDirectoryExists($this->directory->path . '/sites/' . $site->id);

        $pools->reset();
        self::assertNotSame($page, $pools->pool($site, new ArrayContainer(), CachePools::PAGE));
        self::assertSame('kept', $pools->pool($site, new ArrayContainer(), CachePools::PAGE)->getItem('a')->get());
    }

    public function testTheDatabaseStoreSharesWhatWasPurgedThroughTheSitesDatabase(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $container = new ArrayContainer([Connection::class => $connection]);
        $site = SiteFixture::site();
        $first = new CachePools(new TenantCache(store: TenantCache::DATABASE), $this->directory->path . '/one', new Logger('test'));
        $second = new CachePools(new TenantCache(store: TenantCache::DATABASE), $this->directory->path . '/two', new Logger('test'));
        $one = $first->pool($site, $container, CachePools::PAGE);
        $two = $second->pool($site, $container, CachePools::PAGE);
        self::assertInstanceOf(TagAwareAdapter::class, $one);
        foreach ([$one, $two] as $pool) {
            $pool->save($pool->getItem('page')->set('old')->tag(CachePools::tags(['page:12'])));
        }

        $one->invalidateTags(CachePools::tags(['page:12']));
        // A server remembers the versions it just read for 0.15 s (Symfony Cache); another request reads them again.
        usleep(200_000);

        self::assertFalse($two->getItem('page')->isHit(), 'the other server stops using its copy');
    }

    public function testAStoreThatCanTBeUsedKeepsNothingAndSaysWhy(): void
    {
        $log = new TestHandler();
        $unreachable = new CachePools(new TenantCache(store: TenantCache::REDIS, redis: new RedisServer('127.0.0.1', 1, timeout: 0.1)), $this->directory->path, new Logger('test', [$log]));
        $unset = new CachePools(new TenantCache(store: TenantCache::REDIS), $this->directory->path, new Logger('test', [$log]));
        $given = new CachePools(new TenantCache(store: TenantCache::REDIS), $this->directory->path, new Logger('test', [$log]), static fn (): \Redis => throw new \RuntimeException('Connection refused'));

        foreach ([$unreachable, $unset, $given] as $pools) {
            $pool = $pools->pool(SiteFixture::site(), new ArrayContainer(), CachePools::PAGE);
            $pool->save($pool->getItem('a')->set('kept'));
            self::assertFalse($pool->getItem('a')->isHit());
        }
        self::assertCount(3, $log->getRecords());
        self::assertSame(['redis', 'demo', 'Connection refused'], [$log->getRecords()[2]->context['store'], $log->getRecords()[2]->context['site'], $log->getRecords()[2]->context['message']]);
    }

    public function testTagsAreWrittenWithoutTheColonTheStoreReserves(): void
    {
        self::assertSame(['site.all', 'page.12', 'acme_event.4-a'], CachePools::tags(['site:all', 'page:12', 'acme_event:4-a', 'page:12']));
    }
}
