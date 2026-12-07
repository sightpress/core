<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Site;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Site\CachedSiteSettings;
use SightPress\Core\Site\DbalSiteSettings;
use SightPress\Core\Tests\Support\CoreSiteDatabase;
use SightPress\Core\Tests\Support\MemoryReadCache;
use SightPress\Core\Tests\Support\RecordingPurger;

#[CoversClass(CachedSiteSettings::class)]
#[UsesNamespace('SightPress\Core')]
final class CachedSiteSettingsTest extends TestCase
{
    public function testReadsEverySettingOnceAndThenFromTheCache(): void
    {
        $database = new CoreSiteDatabase();
        new DbalSiteSettings($database->connection)->set('site.name', 'Riverside');
        $cache = new MemoryReadCache();

        $first = new CachedSiteSettings(new DbalSiteSettings($database->connection), $cache, new RecordingPurger());
        $second = new CachedSiteSettings(new DbalSiteSettings($database->connection), $cache, new RecordingPurger());

        self::assertSame('Riverside', $first->get('site.name'));
        self::assertNull($first->get('site.tagline'));
        self::assertSame('Riverside', $second->get('site.name'));
        self::assertSame(1, $cache->computed, 'the next request reads them from the cache');
    }

    public function testAChangedValueIsStoredDropsTheCacheAndPurgesThePages(): void
    {
        $database = new CoreSiteDatabase();
        $cache = new MemoryReadCache();
        $purger = new RecordingPurger();
        $settings = new CachedSiteSettings(new DbalSiteSettings($database->connection), $cache, $purger);
        $settings->get('site.name');

        $settings->set('site.name', 'Riverside');
        $settings->set('site.name', 'Riverside');

        self::assertSame('Riverside', $settings->get('site.name'));
        self::assertSame('Riverside', new CachedSiteSettings(new DbalSiteSettings($database->connection), $cache, $purger)->get('site.name'), 'another request sees it at once');
        self::assertSame(1, $purger->sites, 'writing the same value again changes nothing');
    }
}
