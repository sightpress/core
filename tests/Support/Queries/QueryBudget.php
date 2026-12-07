<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Queries;

use PHPUnit\Framework\Assert;

/**
 * Query budgets (H-2.4): what a request may cost the database. A request fails its budget when it runs more statements
 * than the budget allows, or the same statement shape (literals and `IN` lists taken out) more than
 * {@see MAX_REPEATS} times: a loop that loads things one by one (N+1) grows with the site, a budget doesn't. The
 * cache store's reads of its tag versions (one per cached item) count towards the budget but not as repeats.
 *
 * Raising a budget needs a reason in the PR and a note in ADR-0096.
 */
final class QueryBudget
{
    /** The most times one statement shape may run in a request. */
    public const int MAX_REPEATS = 5;

    public static function assertWithin(QueryCounter $counter, int $budget, string $what): void
    {
        $shapes = $counter->shapes();
        // The cache store reads the versions of each entry's tags: one statement per cached item, not a loop over data.
        $repeated = array_filter($shapes, static fn (int $times, string $shape): bool => $times > self::MAX_REPEATS && !str_contains($shape, 'cache_tags'), ARRAY_FILTER_USE_BOTH);
        Assert::assertSame([], $repeated, sprintf('%s runs the same statement more than %d times (one by one, N+1):', $what, self::MAX_REPEATS));
        Assert::assertLessThanOrEqual($budget, $counter->count(), sprintf(
            "%s ran %d statements; its budget is %d:\n%s",
            $what,
            $counter->count(),
            $budget,
            implode("\n", array_map(static fn (string $shape, int $times): string => $times . '× ' . mb_substr($shape, 0, 160), array_keys($shapes), $shapes)),
        ));
    }
}
