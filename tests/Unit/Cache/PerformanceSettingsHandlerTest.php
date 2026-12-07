<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Cache;

use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use SightPress\Core\Cache\CachePools;
use SightPress\Core\Cache\Http\PerformanceSettingsHandler;
use SightPress\Core\Cache\PageCacheClearing;
use SightPress\Core\Cache\SitePageCachePurger;
use SightPress\Core\Tenant\TenantCache;
use SightPress\Core\Tests\Support\AdminFixture;
use SightPress\Core\Tests\Support\ArrayContainer;
use SightPress\Core\Tests\Support\RecordingAuditTrail;
use SightPress\Core\Tests\Support\RecordingEvents;
use SightPress\Core\Tests\Support\TemporaryDirectory;
use SightPress\Module\Event\PageCachePurged;
use Slim\Exception\HttpForbiddenException;

#[CoversClass(PerformanceSettingsHandler::class)]
#[CoversClass(PageCacheClearing::class)]
#[UsesNamespace('SightPress\Core')]
final class PerformanceSettingsHandlerTest extends TestCase
{
    private AdminFixture $fixture;

    private TemporaryDirectory $directory;

    private RecordingEvents $events;

    private RecordingAuditTrail $audit;

    protected function setUp(): void
    {
        $this->fixture = new AdminFixture();
        $this->directory = new TemporaryDirectory();
        $this->events = new RecordingEvents();
        $this->audit = new RecordingAuditTrail();
    }

    protected function tearDown(): void
    {
        $this->directory->remove();
    }

    public function testSaysPagesAreKeptReadyAndUpdateByThemselves(): void
    {
        $admin = $this->fixture->auth->user('ada@example.org', 'admin');

        $html = (string) $this->handler(new TenantCache(store: TenantCache::DATABASE, ttl: 1800, sharedMaxAge: 60))->handle($this->fixture->request($admin, path: PerformanceSettingsHandler::PATH))->getBody();

        self::assertStringContainsString('<h1>Performance</h1>', $html);
        self::assertStringContainsString('<strong>It is on.</strong>', $html);
        self::assertStringContainsString('at least every 30 minutes. Every server of the site shares what is kept.', $html);
        self::assertStringContainsString('may show a page up to 60 seconds old', $html);
        self::assertStringContainsString('<form method="post" action="/admin/settings/performance">', $html);
        self::assertStringContainsString('<button type="submit">Clear the page cache</button>', $html);
    }

    public function testSaysWhenItIsOffAndNothingIsShared(): void
    {
        $admin = $this->fixture->auth->user('ada@example.org', 'admin');

        $off = (string) $this->handler(new TenantCache(enabled: false))->handle($this->fixture->request($admin, path: PerformanceSettingsHandler::PATH))->getBody();
        $files = (string) $this->handler(new TenantCache(store: TenantCache::FILES))->handle($this->fixture->request($admin, path: PerformanceSettingsHandler::PATH))->getBody();

        self::assertStringContainsString('<strong>It is off.</strong> Every page is made again for each visit.', $off);
        self::assertStringNotContainsString('Every server of the site shares', $files);
        self::assertStringNotContainsString('seconds old', $files);
    }

    public function testClearingPurgesTheSiteAndIsRecordedWithWhoDidIt(): void
    {
        $admin = $this->fixture->auth->user('ada@example.org', 'admin');

        $response = $this->handler()->handle($this->fixture->request($admin, 'POST', PerformanceSettingsHandler::PATH));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame(PerformanceSettingsHandler::PATH, $response->getHeaderLine('Location'));
        self::assertEquals([new PageCachePurged([], true, (int) $admin->id())], $this->events->events);
        self::assertSame([['cache.cleared', 'Cleared the page cache.', (int) $admin->id(), 'site', ['via' => 'admin']]], array_map(static fn ($r) => [$r->action, $r->summary, $r->actorId, $r->subjectType, $r->details], $this->audit->records));
    }

    public function testTheCommandLineClearsWithoutAPerson(): void
    {
        $this->clearing()->clear(null);

        self::assertEquals([new PageCachePurged([], true)], $this->events->events);
        self::assertSame([null, ['via' => 'cli']], [$this->audit->records[0]->actorId, $this->audit->records[0]->details]);
    }

    public function testOnlyPeopleWhoManagePerformanceMayUseIt(): void
    {
        $this->expectException(HttpForbiddenException::class);

        $this->handler()->handle($this->fixture->request($this->fixture->auth->user('bea@example.org', 'editor'), path: PerformanceSettingsHandler::PATH));
    }

    private function handler(TenantCache $config = new TenantCache()): PerformanceSettingsHandler
    {
        return new PerformanceSettingsHandler($this->fixture->shell(), $this->clearing(), $config);
    }

    private function clearing(): PageCacheClearing
    {
        $pools = new CachePools(new TenantCache(store: TenantCache::FILES), $this->directory->path, new Logger('test'));

        return new PageCacheClearing(new SitePageCachePurger($pools, $this->fixture->auth->site, new ArrayContainer([EventDispatcherInterface::class => $this->events])), $this->audit);
    }
}
