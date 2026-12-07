<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Cache;

use Doctrine\DBAL\Connection;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Cache\CachePools;
use SightPress\Core\Cache\Migrations\Version20261207100000;
use SightPress\Core\Tenant\TenantCache;
use SightPress\Core\Tests\Support\ArrayContainer;
use SightPress\Core\Tests\Support\CoreSiteDatabase;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TemporaryDirectory;

#[CoversClass(Version20261207100000::class)]
#[UsesNamespace('SightPress\Core')]
final class CacheTableTest extends TestCase
{
    public function testASiteVisitedBeforeItsMigrationStillMigrates(): void
    {
        $database = new CoreSiteDatabase(migrate: false);
        $directory = new TemporaryDirectory();
        // The update is deployed and a page is visited before `site:migrate`: the cache store makes its own table.
        $pool = new CachePools(new TenantCache(store: TenantCache::DATABASE), $directory->path, new Logger('test'))
            ->pool(SiteFixture::site(), new ArrayContainer([Connection::class => $database->connection]), CachePools::PAGE);
        $pool->save($pool->getItem('home')->set('x')->tag(CachePools::tags([CachePools::SITE_TAG])));
        self::assertContains(CachePools::TAGS_TABLE, $database->connection->createSchemaManager()->listTableNames());

        $database->migrate();

        self::assertContains(CachePools::TAGS_TABLE, $database->tables());
        $directory->remove();
    }
}
