<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Performance;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Tests\Fixtures\LargeSite\LargeSite;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\Queries\QueryCounter;

/**
 * The large site fixture and the query counter (H-2.0), on a small copy of the site: the same shape the benchmark
 * group builds with 10,000 pages, so a change that breaks the fixture fails here on every engine of the DB matrix.
 */
#[CoversNothing]
final class LargeSiteTest extends TestCase
{
    private static ?LargeSite $fixture = null;

    public static function tearDownAfterClass(): void
    {
        self::$fixture?->remove();
        self::$fixture = null;
    }

    private static function fixture(): LargeSite
    {
        return self::$fixture ??= LargeSite::build('large_site', pages: 400, media: 30, people: 25);
    }

    public function testItHasThePagesMediaAndPeopleAskedFor(): void
    {
        $fixture = self::fixture();

        self::assertSame(400, $fixture->count('pages'));
        // Every page the fixture writes is in both languages; only a starter page or two may be in one.
        self::assertGreaterThanOrEqual(790, $fixture->count('page_translations'));
        self::assertGreaterThanOrEqual(30, $fixture->count('media'));
        self::assertGreaterThanOrEqual(25, $fixture->count('users'));
        self::assertGreaterThan(0, $fixture->count('search_document'));
    }

    public function testEveryPageHasItsOwnAddressInBothLanguages(): void
    {
        $fixture = self::fixture();

        self::assertSame(0, $fixture->countOf('SELECT COUNT(*) FROM (SELECT locale, url_path FROM page_translations GROUP BY locale, url_path HAVING COUNT(*) > 1) d'));
        self::assertSame(0, $fixture->countOf('SELECT COUNT(*) FROM pages p WHERE p.parent_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM pages q WHERE q.id = p.parent_id)'));
        self::assertSame(0, $fixture->countOf("SELECT COUNT(*) FROM pages WHERE tree_path = '' OR tree_path IS NULL"));
    }

    public function testItsPagesRenderInBothLanguagesAndTheCounterSeesTheirQueries(): void
    {
        $fixture = self::fixture();
        $visitor = new Browser($fixture->site->kernel, 'https://example.org');
        $deep = $fixture->deepPage();
        self::assertGreaterThan(0, $deep);

        $counter = QueryCounter::attach($fixture->site->container());
        $events = $visitor->request('GET', '/events');
        $listed = $counter->count();
        $page = $visitor->request('GET', $fixture->path($deep));
        $translated = $visitor->request('GET', '/pt-pt' . $fixture->path($deep, 'pt-PT'));
        $home = $visitor->request('GET', '/');

        self::assertSame(200, $events->getStatusCode(), (string) $events->getBody());
        self::assertStringContainsString('<h1', (string) $events->getBody());
        self::assertSame(200, $page->getStatusCode());
        self::assertSame(200, $translated->getStatusCode());
        self::assertSame(200, $home->getStatusCode());
        self::assertGreaterThan(0, $listed);
        self::assertGreaterThan($listed, $counter->count());
        self::assertNotSame([], $counter->shapes());
    }

    public function testTheEveryBlockPageRenders(): void
    {
        $fixture = self::fixture();

        $response = new Browser($fixture->site->kernel, 'https://example.org')->request('GET', $fixture->path($fixture->everyBlockId));

        self::assertSame(200, $response->getStatusCode());
    }
}
