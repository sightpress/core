<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Performance;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Tests\Fixtures\LargeSite\LargeSite;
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
    use MeasuresQueryBudgets;

    private static ?LargeSite $fixture = null;

    private static int $longPage = 0;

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
        yield 'search' => ['/search?q=library', false, 21, 10];
        yield 'sitemap' => ['/sitemap-en-gb.xml', false, 10, 4];
        yield 'llms.txt' => ['/llms.txt', false, 10, 4];
        yield 'Markdown alternate' => ['deep.md', false, 12, 6];
        yield 'not found' => ['/no-such-page', false, 11, 5];
        yield from self::adminBudgets();
    }

    /**
     * The admin screens' budgets, the same on every size of site (H-2.9, {@see AdminAtScaleTest}).
     *
     * @return iterable<string, array{string, bool, int, int}>
     */
    public static function adminBudgets(): iterable
    {
        yield 'admin dashboard' => ['/admin', true, 25, 19];
        yield 'admin page list' => ['/admin/pages', true, 19, 13];
        yield 'admin page list, a long level' => ['events', true, 21, 15];
        yield 'admin page list, filtered' => ['/admin/pages?q=a&state=published&sort=changed&page=2', true, 20, 14];
        yield 'admin page editor' => ['editor', true, 28, 22];
        yield 'admin page editor, finding where to move it' => ['editor-move', true, 28, 22];
        yield 'admin page editor, 200 blocks' => ['editor-long', true, 28, 22];
        yield 'admin new page, finding where it goes' => ['/admin/pages/new?parent_q=a', true, 15, 9];
        yield 'admin media library' => ['/admin/media?page=2', true, 16, 10];
        yield 'admin users table' => ['/admin/users?sort=role&page=2', true, 16, 10];
    }

    #[DataProvider('budgets')]
    public function testEveryPageTypeStaysWithinItsBudget(string $page, bool $signedIn, int $cold, int $warm): void
    {
        $fixture = self::fixture();

        self::assertContains($this->assertWithinBudget($fixture, $page, $signedIn, $cold, $warm, self::$longPage), [200, 404]);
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
        if (self::$fixture === null) {
            self::$fixture = LargeSite::build('query_budget', pages: 400, media: 30, people: 25);
            self::$longPage = self::$fixture->longPage();
        }

        return self::$fixture;
    }
}
