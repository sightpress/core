<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Performance;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Cache\CachePools;
use SightPress\Core\Cache\SitePageCachePurger;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tests\Fixtures\LargeSite\LargeSite;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\Queries\QueryBudget;
use SightPress\Core\Tests\Support\Queries\QueryCounter;
use SightPress\Core\User\UserRepository;

/**
 * Query budgets per page type and admin screen (H-2.4), on a copy of the large site, on every engine of the DB matrix.
 * Each page is asked for as PHP-FPM serves it (a new site container and new cache pools): `cold` with the read cache
 * empty, `warm` with it filled. Public pages are made fresh (a SightPress cookie keeps the page cache out of the way).
 * The budgets come from the H-2.0 baselines after H-2.1 and H-2.3 (ADR-0096); they don't grow with the site, so a
 * page that starts loading things one by one fails here, as the N+1 check does at once.
 */
#[CoversNothing]
final class QueryBudgetTest extends TestCase
{
    private static ?LargeSite $fixture = null;

    public static function tearDownAfterClass(): void
    {
        self::$fixture?->remove();
        self::$fixture = null;
    }

    /**
     * @return iterable<string, array{string, bool, int, int}> path (or a name the test resolves), signed in, cold, warm
     */
    public static function budgets(): iterable
    {
        yield 'home' => ['/', false, 18, 8];
        yield 'page with every block' => ['every-block', false, 25, 15];
        yield 'page two levels down' => ['deep', false, 21, 11];
        yield 'page in Portuguese' => ['deep-pt', false, 21, 11];
        yield 'page list' => ['/events', false, 22, 12];
        yield 'search' => ['/search?q=library', false, 19, 8];
        yield 'sitemap' => ['/sitemap-en-gb.xml', false, 10, 4];
        yield 'llms.txt' => ['/llms.txt', false, 10, 4];
        yield 'Markdown alternate' => ['deep.md', false, 12, 6];
        yield 'not found' => ['/no-such-page', false, 11, 5];
        yield 'admin dashboard' => ['/admin', true, 25, 19];
        yield 'admin page list' => ['/admin/pages', true, 15, 9];
        yield 'admin page editor' => ['editor', true, 28, 22];
        yield 'admin media library' => ['/admin/media', true, 16, 10];
        yield 'admin users table' => ['/admin/users', true, 16, 10];
    }

    #[DataProvider('budgets')]
    public function testEveryPageTypeStaysWithinItsBudget(string $page, bool $signedIn, int $cold, int $warm): void
    {
        $fixture = self::fixture();
        $browser = $signedIn ? $fixture->signIn() : new Browser($fixture->site->kernel, 'https://example.org');
        $browser->cookies['sightpress_budget'] = '1';
        $path = match ($page) {
            'every-block' => $fixture->path($fixture->everyBlockId),
            'deep' => $fixture->path($fixture->deepPage()),
            'deep-pt' => '/pt-pt' . $fixture->path($fixture->deepPage(), 'pt-PT'),
            'deep.md' => $fixture->path($fixture->deepPage()) . '.md',
            'editor' => '/admin/pages/' . $fixture->everyBlockId,
            default => $page,
        };
        $browser->request('GET', $path);

        $counter = $this->next($fixture, empty: true);
        $status = $browser->request('GET', $path)->getStatusCode();
        QueryBudget::assertWithin($counter, $cold, $path . ' (cold)');
        $counter = $this->next($fixture, empty: false);
        $browser->request('GET', $path);
        QueryBudget::assertWithin($counter, $warm, $path . ' (warm)');
        self::assertContains($status, [200, 404]);
    }

    public function testALoopThatLoadsAuthorsOneByOneFails(): void
    {
        $fixture = self::fixture();
        $counter = $this->next($fixture, empty: false);
        $users = Services::get($fixture->site->container(), UserRepository::class);
        foreach (range(1, 12) as $id) {
            $users->find($id);
        }

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('runs the same statement more than 5 times (one by one, N+1)');

        QueryBudget::assertWithin($counter, 100, 'a list of authors');
    }

    private static function fixture(): LargeSite
    {
        return self::$fixture ??= LargeSite::build('query_budget', pages: 400, media: 30, people: 25);
    }

    /**
     * The next request as PHP-FPM serves it, with the read cache emptied first when `$empty`; counts its queries.
     */
    private function next(LargeSite $fixture, bool $empty): QueryCounter
    {
        $tenant = $fixture->site->kernel->container();
        if ($empty) {
            Services::get($fixture->site->container(), SitePageCachePurger::class)->purgeSite();
        }
        Services::get($tenant, SiteContainerFactory::class)->evict('demo');
        Services::get($tenant, CachePools::class)->reset();

        return QueryCounter::attach($fixture->site->container());
    }
}
