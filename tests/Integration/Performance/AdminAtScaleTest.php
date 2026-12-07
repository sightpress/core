<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Performance;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Tests\Fixtures\LargeSite\LargeSite;

/**
 * The admin screens at scale (H-2.9): on a copy of the large site five times the size of {@see QueryBudgetTest}'s
 * (2,000 pages, 2,000 media items, 300 people and a page with 200 blocks), every admin screen stays within the same
 * budget, so none of them grows with the site: lists are read a screenful at a time and the places a page can go are
 * found by their title.
 */
#[CoversNothing]
final class AdminAtScaleTest extends TestCase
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
     * @return iterable<string, array{string, bool, int, int}>
     */
    public static function screens(): iterable
    {
        return QueryBudgetTest::adminBudgets();
    }

    #[DataProvider('screens')]
    public function testEveryAdminScreenStaysWithinTheBudgetOfASmallerSite(string $page, bool $signedIn, int $cold, int $warm): void
    {
        $fixture = self::fixture();

        self::assertSame(200, $this->assertWithinBudget($fixture, $page, $signedIn, $cold, $warm, self::$longPage));
    }

    private static function fixture(): LargeSite
    {
        if (self::$fixture === null) {
            self::$fixture = LargeSite::build('admin_at_scale', pages: 2_000, media: 2_000, people: 300);
            self::$longPage = self::$fixture->longPage();
        }

        return self::$fixture;
    }
}
