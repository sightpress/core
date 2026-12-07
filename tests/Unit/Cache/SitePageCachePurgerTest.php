<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Cache;

use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use SightPress\Core\Cache\CachePools;
use SightPress\Core\Cache\SitePageCachePurger;
use SightPress\Core\Cache\SiteReadCache;
use SightPress\Core\Tenant\TenantCache;
use SightPress\Core\Tests\Support\ArrayContainer;
use SightPress\Core\Tests\Support\RecordingEvents;
use SightPress\Core\Tests\Support\SiteFixture;
use SightPress\Core\Tests\Support\TemporaryDirectory;
use SightPress\Module\Event\PageCachePurged;
use SightPress\Module\Exception\InvalidValueException;

#[CoversClass(SitePageCachePurger::class)]
#[CoversClass(SiteReadCache::class)]
#[UsesNamespace('SightPress\Core\Cache')]
#[UsesNamespace('SightPress\Core\Tenant')]
#[UsesNamespace('SightPress\Core\Infrastructure')]
final class SitePageCachePurgerTest extends TestCase
{
    private TemporaryDirectory $directory;

    private CachePools $pools;

    private RecordingEvents $events;

    private ArrayContainer $container;

    private int $computed = 0;

    protected function setUp(): void
    {
        $this->directory = new TemporaryDirectory();
        $this->pools = new CachePools(new TenantCache(store: TenantCache::FILES), $this->directory->path, new Logger('test'));
        $this->events = new RecordingEvents();
        $this->container = new ArrayContainer([EventDispatcherInterface::class => $this->events]);
    }

    protected function tearDown(): void
    {
        $this->directory->remove();
    }

    public function testPurgingATagDropsThePagesAndReadEntriesThatHaveItAndSaysSo(): void
    {
        $page = $this->pools->pool(SiteFixture::site(), $this->container, CachePools::PAGE);
        $page->save($page->getItem('twelve')->set('x')->tag(CachePools::tags(['page:12'])));
        $page->save($page->getItem('thirteen')->set('x')->tag(CachePools::tags(['page:13'])));
        $read = $this->read();
        $read->get('acme.events', 'next', static fn (): string => 'a', ['page:12']);

        $this->purger()->purgeTags('page:12', 'page:12', 'menu:main');

        self::assertFalse($page->getItem('twelve')->isHit());
        self::assertTrue($page->getItem('thirteen')->isHit());
        self::assertSame('b', $read->get('acme.events', 'next', static fn (): string => 'b'));
        self::assertEquals([new PageCachePurged(['page:12', 'menu:main'], false)], $this->events->events);
    }

    public function testNoTagsPurgesNothing(): void
    {
        $this->purger()->purgeTags();

        self::assertSame([], $this->events->events);
    }

    public function testRefusesATagThatIsNotKindAndId(): void
    {
        $this->expectException(InvalidValueException::class);

        $this->purger()->purgeTags('everything');
    }

    public function testPurgingTheSiteDropsEverythingAndNamesWhoClearedIt(): void
    {
        $page = $this->pools->pool(SiteFixture::site(), $this->container, CachePools::PAGE);
        $page->save($page->getItem('home')->set('x')->tag(CachePools::tags([CachePools::SITE_TAG])));
        $read = $this->read();
        $read->get('acme.events', 'next', static fn (): string => 'a');

        $this->purger()->purgeSite();
        $this->purger()->clearSite(7);

        self::assertFalse($page->getItem('home')->isHit());
        self::assertSame('b', $read->get('acme.events', 'next', static fn (): string => 'b'));
        self::assertEquals([new PageCachePurged([], true), new PageCachePurged([], true, 7)], $this->events->events);
    }

    public function testTheReadCacheKeepsEachModulesAnswersApart(): void
    {
        $read = $this->read();
        $compute = function (): array {
            ++$this->computed;

            return ['next' => 'Concert'];
        };

        self::assertSame(['next' => 'Concert'], $read->get('acme.events', 'next', $compute, ttl: 60));
        self::assertSame(['next' => 'Concert'], $read->get('acme.events', 'next', $compute));
        self::assertSame('other', $read->get('acme.tickets', 'next', static fn (): string => 'other'));
        self::assertSame(1, $this->computed);

        $read->delete('acme.events', 'next');
        $read->get('acme.events', 'next', $compute);
        self::assertSame(2, $this->computed);
        $read->clear('acme.events');
        $read->get('acme.events', 'next', $compute);
        self::assertSame(3, $this->computed);
        self::assertSame('other', $read->get('acme.tickets', 'next', static fn (): string => 'again'), 'another module’s entries stay');
    }

    public function testTheReadCacheRefusesWhatTheContractRefuses(): void
    {
        $read = $this->read();
        $refused = [];
        foreach ([
            'key' => static fn (): mixed => $read->get('acme.events', 'a key', static fn (): int => 1),
            'module' => static fn (): mixed => $read->get('Acme Events', 'next', static fn (): int => 1),
            'tag' => static fn (): mixed => $read->get('acme.events', 'next', static fn (): int => 1, ['page 1']),
            'ttl' => static fn (): mixed => $read->get('acme.events', 'next', static fn (): int => 1, [], 0),
        ] as $what => $call) {
            try {
                $call();
            } catch (InvalidValueException $exception) {
                $refused[$what] = $exception->getMessage();
            }
        }

        self::assertSame(['key', 'module', 'tag', 'ttl'], array_keys($refused));
        self::assertStringContainsString('Read cache key is not valid ("a key")', $refused['key'] ?? '');
        self::assertStringContainsString('Time to keep "next" must be at least one second (0).', $refused['ttl'] ?? '');
    }

    private function purger(): SitePageCachePurger
    {
        return new SitePageCachePurger($this->pools, SiteFixture::site(), $this->container);
    }

    private function read(): SiteReadCache
    {
        return new SiteReadCache($this->pools, SiteFixture::site(), $this->container);
    }
}
