<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Performance;

use SightPress\Core\Cache\CachePools;
use SightPress\Core\Cache\SitePageCachePurger;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tests\Fixtures\LargeSite\LargeSite;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\Queries\QueryBudget;
use SightPress\Core\Tests\Support\Queries\QueryCounter;

/**
 * Asking for a page as PHP-FPM serves it (a new site container and new cache pools) and checking its query budget,
 * cold (read cache empty) and warm, on a copy of the large site (H-2.4, H-2.9).
 */
trait MeasuresQueryBudgets
{
    /**
     * Asks for the page twice after a first look, and checks both requests against their budgets. Returns the status.
     */
    private function assertWithinBudget(LargeSite $fixture, string $page, bool $signedIn, int $cold, int $warm, int $longPage): int
    {
        $browser = $signedIn ? $fixture->signIn() : new Browser($fixture->site->kernel, 'https://example.org');
        $browser->cookies['sightpress_budget'] = '1';
        $path = self::resolve($fixture, $page, $longPage);
        $browser->request('GET', $path);

        $counter = $this->next($fixture, empty: true);
        $status = $browser->request('GET', $path)->getStatusCode();
        QueryBudget::assertWithin($counter, $cold, $path . ' (cold)');
        $counter = $this->next($fixture, empty: false);
        $browser->request('GET', $path);
        QueryBudget::assertWithin($counter, $warm, $path . ' (warm)');

        return $status;
    }

    /**
     * The address of a page the budgets name rather than give.
     */
    private static function resolve(LargeSite $fixture, string $page, int $longPage): string
    {
        return match ($page) {
            'every-block' => $fixture->path($fixture->everyBlockId),
            'deep' => $fixture->path($fixture->deepPage()),
            'deep-pt' => '/pt-pt' . $fixture->path($fixture->deepPage(), 'pt-PT'),
            'deep.md' => $fixture->path($fixture->deepPage()) . '.md',
            'editor' => '/admin/pages/' . $fixture->everyBlockId,
            'editor-move' => '/admin/pages/' . $fixture->everyBlockId . '?move_q=a',
            'editor-long' => '/admin/pages/' . $longPage,
            'events' => '/admin/pages?under=' . $fixture->sectionId(0) . '&page=3',
            default => $page,
        };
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
