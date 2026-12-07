<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Benchmark;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tests\Fixtures\LargeSite\LargeSite;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\Queries\QueryCounter;

/**
 * Render time and queries per page type on the large site (H-2.0): the baselines of ADR-0096, and the numbers the
 * query budgets (H-2.4) and the cache (H-2.1, H-2.3) are measured against. Not part of the default run:
 *
 *     composer benchmark                     # 10,000 pages, 10,000 media items, 1,000 people
 *     SIGHTPRESS_BENCHMARK_PAGES=2000 composer benchmark
 *
 * Each page type is requested `SIGHTPRESS_BENCHMARK_RUNS` times (default 7) with a new site container each time, as
 * PHP-FPM serves it, and as often again with one container kept, as a long-running worker would; the median and the
 * slowest time are kept, with the CPU time (steadier than the wall clock on a busy machine) and the queries of the last
 * request. The results go to `var/benchmark/<engine>.json` and a
 * Markdown table to `var/benchmark/<engine>.md`.
 *
 * @phpstan-type Runs array{cpu_ms: float, median_ms: float, max_ms: float, queries: int, orm_queries: int, repeated: int}
 * @phpstan-type Result array{path: string, status: int, fresh: Runs, kept: Runs}
 */
#[CoversNothing]
#[Group('benchmark')]
final class RenderTimeBenchmark extends TestCase
{
    public function testRenderTimeAndQueriesPerPageType(): void
    {
        $pages = self::setting('SIGHTPRESS_BENCHMARK_PAGES', 10_000);
        $runs = max(1, self::setting('SIGHTPRESS_BENCHMARK_RUNS', 7));
        $fixture = LargeSite::build('benchmark', pages: $pages, media: $pages, people: intdiv($pages, 10));
        try {
            $results = $this->measure($fixture, $runs);
            $this->write($fixture, $results, $pages, $runs);
        } finally {
            $fixture->remove();
        }

        // H-2.0: the fixture builds in under a few minutes on every engine.
        self::assertLessThan(600.0, $fixture->timings['total'], 'The large site took too long to build.');
        foreach ($results as $name => $result) {
            self::assertContains($result['status'], [200, 404], $name);
        }
    }

    /**
     * @return array<string, Result>
     */
    private function measure(LargeSite $fixture, int $runs): array
    {
        $path = $fixture->path(...);
        $deep = $fixture->deepPage();
        $visitor = new Browser($fixture->site->kernel, 'https://example.org');
        $editor = $fixture->signIn();

        $types = [
            'home' => [$visitor, '/'],
            'page with every block' => [$visitor, $path($fixture->everyBlockId)],
            'page two levels down' => [$visitor, $path($deep)],
            'page in Portuguese' => [$visitor, '/pt-pt' . $path($deep, 'pt-PT')],
            'page list of 500' => [$visitor, '/events'],
            'search' => [$visitor, '/search?q=library+garden'],
            'sitemap' => [$visitor, '/sitemap-en-gb.xml'],
            'llms.txt' => [$visitor, '/llms.txt'],
            'Markdown alternate' => [$visitor, $path($deep) . '.md'],
            'not found (404)' => [$visitor, '/no-such-page-here'],
            'admin dashboard' => [$editor, '/admin'],
            'admin page list' => [$editor, '/admin/pages'],
            'admin page editor' => [$editor, '/admin/pages/' . $fixture->everyBlockId],
            'admin media library' => [$editor, '/admin/media'],
            'admin users table' => [$editor, '/admin/users'],
        ];

        $results = [];
        foreach ($types as $name => [$browser, $url]) {
            $results[$name] = $this->type($fixture, $browser, $url, $runs);
        }

        return $results;
    }

    /**
     * A page type, measured two ways after one request that fills the file caches (compiled templates and the like):
     * `fresh` with a new site container for every request, as PHP-FPM serves it (nothing memoised between requests),
     * and `kept` with one container for all of them, as a worker that stays up would.
     *
     * @return Result
     */
    private function type(LargeSite $fixture, Browser $browser, string $url, int $runs): array
    {
        $status = $browser->request('GET', $url)->getStatusCode();
        $fresh = $this->runs($fixture, $browser, $url, $runs, evict: true);
        $kept = $this->runs($fixture, $browser, $url, $runs, evict: false);

        return ['path' => $url, 'status' => $status, 'fresh' => $fresh, 'kept' => $kept];
    }

    /**
     * @return Runs
     */
    private function runs(LargeSite $fixture, Browser $browser, string $url, int $runs, bool $evict): array
    {
        $factory = Services::get($fixture->site->kernel->container(), SiteContainerFactory::class);
        $times = [];
        $cpu = [];
        $factory->evict('demo');
        $counter = QueryCounter::attach($fixture->site->container());
        for ($run = 0; $run < $runs; ++$run) {
            if ($evict && $run > 0) {
                $factory->evict('demo');
                $counter = QueryCounter::attach($fixture->site->container());
            }
            $counter->reset();
            $usage = self::cpu();
            $start = hrtime(true);
            $browser->request('GET', $url);
            $times[] = (hrtime(true) - $start) / 1e6;
            $cpu[] = self::cpu() - $usage;
        }
        sort($times);
        sort($cpu);

        return [
            'cpu_ms' => round($cpu[intdiv(count($cpu), 2)], 1),
            'median_ms' => round($times[intdiv(count($times), 2)], 1),
            'max_ms' => round($times[count($times) - 1], 1),
            'queries' => $counter->count(),
            'orm_queries' => $counter->ormCount(),
            'repeated' => max([0, ...array_values($counter->shapes())]),
        ];
    }

    /**
     * Milliseconds of CPU this process has used (user and system): steadier than the wall clock on a busy machine.
     */
    private static function cpu(): float
    {
        $usage = getrusage();
        if ($usage === false) {
            return 0.0;
        }

        $part = static fn (string $key): float => is_numeric($usage[$key] ?? null) ? (float) $usage[$key] : 0.0;

        return ($part('ru_utime.tv_sec') + $part('ru_stime.tv_sec')) * 1e3 + ($part('ru_utime.tv_usec') + $part('ru_stime.tv_usec')) / 1e3;
    }

    private static function setting(string $name, int $default): int
    {
        $value = getenv($name);

        return is_string($value) && ctype_digit($value) ? (int) $value : $default;
    }

    /**
     * @param array<string, Result> $results
     */
    private function write(LargeSite $fixture, array $results, int $pages, int $runs): void
    {
        $engine = $fixture->engine();
        $directory = dirname(__DIR__, 2) . '/var/benchmark';
        if (!is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }
        file_put_contents($directory . '/' . $engine . '.json', json_encode([
            'engine' => $engine,
            'php' => PHP_VERSION,
            'pages' => $pages,
            'runs' => $runs,
            'fixture_seconds' => array_map(static fn (float $seconds): float => round($seconds, 1), $fixture->timings),
            'results' => $results,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");

        $lines = [
            sprintf('%s, PHP %s, %d pages, fixture built in %.0f s, median of %d runs', $engine, PHP_VERSION, $pages, $fixture->timings['total'], $runs),
            '',
            '| Page type | Status | CPU ms | ms (median) | ms (max) | Queries | ORM | Most repeated | Kept: CPU ms | Kept: queries |',
            '|---|---|---|---|---|---|---|---|---|---|',
        ];
        foreach ($results as $name => $r) {
            $lines[] = sprintf('| %s | %d | %.1f | %.1f | %.1f | %d | %d | %d | %.1f | %d |', $name, $r['status'], $r['fresh']['cpu_ms'], $r['fresh']['median_ms'], $r['fresh']['max_ms'], $r['fresh']['queries'], $r['fresh']['orm_queries'], $r['fresh']['repeated'], $r['kept']['cpu_ms'], $r['kept']['queries']);
        }
        file_put_contents($directory . '/' . $engine . '.md', implode("\n", $lines) . "\n");
        fwrite(STDERR, "\n" . implode("\n", $lines) . "\n");
    }
}
