<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Benchmark;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Search\SearchIndex;
use SightPress\Core\Tenant\SiteContainerFactory;
use SightPress\Core\Tests\Fixtures\LargeSite\LargeSite;
use SightPress\Core\Tests\Support\Queries\QueryCounter;

/**
 * Site search at scale (H-2.5, ADR-0098): the search page on the large site answers in under {@see BUDGET_MS} at the
 * 95th percentile, on whichever database the tests run on, for every kind of query in both of the site's languages;
 * the statements it runs read the search tables through their indexes; the rate limit still answers 429; and the
 * time a full rebuild of the index takes is recorded. Not part of the default run; the DB matrix workflow runs it
 * on every engine:
 *
 *     composer benchmark -- --filter SearchBenchmark
 *     SIGHTPRESS_BENCHMARK_PAGES=1000 SIGHTPRESS_BENCHMARK_RUNS=10 composer benchmark -- --filter SearchBenchmark
 *
 * Each query is asked `SIGHTPRESS_BENCHMARK_RUNS` times (default 20) through the whole kernel with a new site
 * container each time, as PHP-FPM serves it, after one request that fills the file caches; every request comes from
 * its own client address, so the rate limit (30 searches a minute per client) never answers instead. The results go
 * to `var/benchmark/search-<engine>.json` and `.md`.
 *
 * @phpstan-type Measure array{locale: string, kind: string, text: string, status: int, hits: int, p50_ms: float, p95_ms: float, max_ms: float, cpu_ms: float, queries: int}
 */
#[CoversNothing]
#[Group('benchmark')]
final class SearchBenchmark extends TestCase
{
    /** The search page must answer faster than this at the 95th percentile. */
    public const float BUDGET_MS = 200.0;

    /**
     * What is searched for, by language and kind: words every page has (the fixture's vocabulary is small, so one
     * word is on thousands of pages), several words, a phrase in quotes, a word no page has, and words typed with
     * accents (folded away in English, part of the words in Portuguese).
     */
    private const array QUERIES = [
        'en-GB' => [
            'one word' => 'library',
            'several words' => 'library garden tickets',
            'phrase' => '"walking tour"',
            'no result' => 'zeppelin',
            'accented' => 'Múseum gárden',
        ],
        'pt-PT' => [
            'one word' => 'biblioteca',
            'several words' => 'biblioteca jardim bilhetes',
            'phrase' => '"fim de semana"',
            'no result' => 'zepelim',
            'accented' => 'exposição coleção',
        ],
    ];

    private static ?LargeSite $fixture = null;

    private static int $client = 0;

    public static function setUpBeforeClass(): void
    {
        $pages = self::setting('SIGHTPRESS_BENCHMARK_PAGES', 10_000);
        self::$fixture = LargeSite::build('search-benchmark', pages: $pages, media: 100, people: 50);
    }

    public static function tearDownAfterClass(): void
    {
        self::$fixture?->remove();
        self::$fixture = null;
    }

    /**
     * @return array{rebuild_s: float, results: list<Measure>}
     */
    public function testTheSearchPageAnswersWithinBudget(): array
    {
        $fixture = self::fixture();
        $runs = max(1, self::setting('SIGHTPRESS_BENCHMARK_RUNS', 20));

        $results = [];
        foreach (self::QUERIES as $locale => $queries) {
            foreach ($queries as $kind => $text) {
                $results[] = $this->measure($fixture, $locale, $kind, $text, $runs);
            }
        }

        // A full rebuild, as `site:search:reindex` runs it, after the measurements so it can't warm anything for them.
        // A new container: the last measured one has the query counter in front of its connection.
        self::evict($fixture);
        $start = hrtime(true);
        $index = Services::get($fixture->site->container(), SearchIndex::class);
        Services::get($fixture->site->container(), Connection::class)->transactional(static fn (): array => $index->reindex());
        $rebuild = (hrtime(true) - $start) / 1e9;
        self::evict($fixture);

        $this->write($fixture, $results, $rebuild, $runs);

        $over = array_filter($results, static fn (array $result): bool => $result['p95_ms'] >= self::BUDGET_MS);
        self::assertSame([], array_map(static fn (array $result): string => sprintf('%s %s "%s": p95 %.1f ms', $result['locale'], $result['kind'], $result['text'], $result['p95_ms']), array_values($over)), sprintf('Search is over its budget of %.0f ms at the 95th percentile.', self::BUDGET_MS));
        foreach ($results as $result) {
            self::assertSame(200, $result['status'], $result['locale'] . ' ' . $result['kind']);
            self::assertSame($result['kind'] === 'no result', $result['hits'] === 0, $result['locale'] . ' ' . $result['kind'] . ': ' . $result['hits'] . ' results');
        }

        return ['rebuild_s' => $rebuild, 'results' => $results];
    }

    /**
     * Every statement a search runs on the search tables can find its rows through an index: none has to read a whole
     * table (`EXPLAIN` on the engine the tests run on; the code under test uses DBAL only).
     *
     * PostgreSQL rightly prefers reading a table whole when a statement wants a large part of it (the documents of
     * one of two languages, a word on most pages), so there the check asks for the plan with sequential scans turned
     * off: a statement that still reads a table whole has no index it could use. The plans it would choose are
     * recorded too, in `var/benchmark/search-plans-<engine>.txt`.
     */
    public function testSearchStatementsUseTheirIndexes(): void
    {
        $fixture = self::fixture();
        $connection = Services::get($fixture->site->container(), Connection::class);
        $engine = $fixture->engine();
        // Fresh statistics (and on PostgreSQL the visibility map index-only scans need), as a server's autovacuum or
        // ANALYZE would have them after the index was built.
        foreach (['search_document', 'search_posting', 'search_word'] as $table) {
            // MySQL answers ANALYZE TABLE with rows, which must be read before the next statement.
            $connection->fetchAllAssociative(match ($engine) {
                'mysql', 'mariadb' => 'ANALYZE TABLE ' . $table,
                'postgres' => 'VACUUM ANALYZE ' . $table,
                default => 'ANALYZE ' . $table,
            });
        }

        $plans = [];
        $scans = [];
        foreach (self::QUERIES as $locale => $queries) {
            foreach ($queries as $kind => $text) {
                self::evict($fixture);
                $counter = QueryCounter::attach($fixture->site->container());
                $this->search($fixture, $locale, $text);
                foreach ($counter->statements() as $statement) {
                    if (preg_match('/\bsearch_(?:document|posting|word)\b/', $statement['sql']) !== 1 || !str_starts_with(ltrim($statement['sql']), 'SELECT')) {
                        continue;
                    }
                    $plan = self::plan($connection, $engine, $statement['sql'], $statement['params']);
                    $plans[$statement['sql']] = $plan;
                    if ($engine === 'postgres') {
                        $connection->executeStatement('SET enable_seqscan = off');
                        $plan = self::plan($connection, $engine, $statement['sql'], $statement['params']);
                        $connection->executeStatement('RESET enable_seqscan');
                    }
                    foreach (self::fullScans($engine, $plan) as $scan) {
                        $scans[] = sprintf('%s %s: %s in %s', $locale, $kind, $scan, $statement['sql']);
                    }
                }
            }
        }
        self::evict($fixture);

        $lines = [sprintf('Query plans of the search statements on %s', $engine), ''];
        foreach ($plans as $sql => $plan) {
            $lines[] = '    ' . $sql;
            foreach ($plan as $step) {
                $lines[] = '      → ' . $step;
            }
            $lines[] = '';
        }
        self::report('search-plans-' . $engine . '.txt', implode("\n", $lines));

        self::assertNotSame([], $plans, 'No search statement was seen.');
        self::assertSame([], array_values(array_unique($scans)), 'A search statement reads a whole table.');
    }

    /**
     * The 31st search a minute from one client is still turned away.
     */
    public function testTheRateLimitStillApplies(): void
    {
        $fixture = self::fixture();
        $address = '203.0.113.31';
        $statuses = [];
        for ($i = 0; $i < 31; ++$i) {
            $statuses[] = $this->search($fixture, 'en-GB', 'zeppelin', $address)['status'];
        }

        self::assertSame(array_fill(0, 30, 200), array_slice($statuses, 0, 30));
        self::assertSame(429, $statuses[30]);
    }

    /**
     * @return Measure
     */
    private function measure(LargeSite $fixture, string $locale, string $kind, string $text, int $runs): array
    {
        $first = $this->search($fixture, $locale, $text);
        $times = [];
        $cpu = [];
        $queries = 0;
        for ($run = 0; $run < $runs; ++$run) {
            self::evict($fixture);
            $counter = QueryCounter::attach($fixture->site->container());
            $usage = self::cpu();
            $start = hrtime(true);
            $this->search($fixture, $locale, $text);
            $times[] = (hrtime(true) - $start) / 1e6;
            $cpu[] = self::cpu() - $usage;
            $queries = $counter->count();
        }
        sort($times);
        sort($cpu);

        return [
            'locale' => $locale,
            'kind' => $kind,
            'text' => $text,
            'status' => $first['status'],
            'hits' => $first['hits'],
            'p50_ms' => round(self::percentile($times, 0.5), 1),
            'p95_ms' => round(self::percentile($times, 0.95), 1),
            'max_ms' => round(self::percentile($times, 1.0), 1),
            'cpu_ms' => round(self::percentile($cpu, 0.5), 1),
            'queries' => $queries,
        ];
    }

    /**
     * One search through the whole kernel, as a visitor (not signed in) at their own address.
     *
     * @return array{status: int, hits: int}
     */
    private function search(LargeSite $fixture, string $locale, string $text, ?string $address = null): array
    {
        $address ??= sprintf('10.%d.%d.%d', (++self::$client >> 16) & 255, (self::$client >> 8) & 255, self::$client & 255);
        $path = ($locale === 'en-GB' ? '' : '/' . strtolower($locale)) . '/search';
        $request = new ServerRequest('GET', 'https://example.org' . $path . '?q=' . rawurlencode($text), [], null, '1.1', ['REMOTE_ADDR' => $address])
            ->withQueryParams(['q' => $text]);
        $kernel = $fixture->site->kernel;
        $response = $kernel->handle($request);
        $kernel->terminate();

        return ['status' => $response->getStatusCode(), 'hits' => substr_count((string) $response->getBody(), 'class="search-result"')];
    }

    /**
     * The steps of the database's plan for a statement, one line each.
     *
     * @param array<int|string, array{mixed, ParameterType}> $params
     *
     * @return list<string>
     */
    private static function plan(Connection $connection, string $engine, string $sql, array $params): array
    {
        $values = array_map(static fn (array $param): mixed => $param[0], $params);
        $types = array_map(static fn (array $param): ParameterType => $param[1], $params);
        // Prepared statements number their values from 1; DBAL takes a list for `?`.
        ksort($values);
        ksort($types);
        $values = array_values($values);
        $types = array_values($types);

        if ($engine === 'sqlite') {
            return array_map(static fn (array $row): string => self::text($row['detail'] ?? ''), $connection->fetchAllAssociative('EXPLAIN QUERY PLAN ' . $sql, $values, $types));
        }
        if ($engine === 'postgres') {
            return array_map(static fn (array $row): string => trim(self::text(reset($row))), $connection->fetchAllAssociative('EXPLAIN ' . $sql, $values, $types));
        }

        return array_map(
            static fn (array $row): string => sprintf('table %s, type %s, key %s, rows %s, %s', self::text($row['table'] ?? ''), self::text($row['type'] ?? ''), self::text($row['key'] ?? 'none'), self::text($row['rows'] ?? ''), self::text($row['Extra'] ?? '')),
            $connection->fetchAllAssociative('EXPLAIN ' . $sql, $values, $types),
        );
    }

    /**
     * The steps of a plan that read a whole search table.
     *
     * @param list<string> $plan
     *
     * @return list<string>
     */
    private static function fullScans(string $engine, array $plan): array
    {
        $pattern = match ($engine) {
            // `SCAN t` reads the table; `SCAN t USING [COVERING] INDEX` the whole index. `SEARCH` uses a key.
            'sqlite' => '/^SCAN (?:search_\w+|[a-z]\w*)\b/',
            'postgres' => '/\bSeq Scan on search_\w+/',
            default => '/^table \w+, type (?:ALL|index),/',
        };

        return array_values(array_filter($plan, static fn (string $step): bool => preg_match($pattern, $step) === 1));
    }

    private static function fixture(): LargeSite
    {
        return self::$fixture ?? throw new \LogicException('The large site was not built.');
    }

    /**
     * A new site container for the next request, as PHP-FPM would have.
     */
    private static function evict(LargeSite $fixture): void
    {
        // Close the old container's connection first: a container is freed only by the cycle collector, and the 200
        // or so this benchmark builds would otherwise hold more connections than PostgreSQL allows (100).
        Services::get($fixture->site->container(), Connection::class)->close();
        Services::get($fixture->site->kernel->container(), SiteContainerFactory::class)->evict('demo');
        gc_collect_cycles();
    }

    /**
     * The nearest-rank percentile of sorted numbers.
     *
     * @param list<float> $sorted
     */
    private static function percentile(array $sorted, float $fraction): float
    {
        return $sorted[max(0, (int) ceil($fraction * count($sorted)) - 1)] ?? 0.0;
    }

    /**
     * Milliseconds of CPU this process has used (user and system).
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

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param list<Measure> $results
     */
    private function write(LargeSite $fixture, array $results, float $rebuild, int $runs): void
    {
        $engine = $fixture->engine();
        $pages = self::setting('SIGHTPRESS_BENCHMARK_PAGES', 10_000);
        $documents = $fixture->count('search_document');
        $postings = $fixture->count('search_posting');
        self::report('search-' . $engine . '.json', json_encode([
            'engine' => $engine,
            'php' => PHP_VERSION,
            'pages' => $pages,
            'documents' => $documents,
            'postings' => $postings,
            'runs' => $runs,
            'budget_ms' => self::BUDGET_MS,
            'rebuild_s' => round($rebuild, 1),
            'fixture_seconds' => array_map(static fn (float $seconds): float => round($seconds, 1), $fixture->timings),
            'results' => $results,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $lines = [
            sprintf('Search on %s, PHP %s, %d pages (%d documents, %d postings), %d runs per query, index rebuilt in %.1f s', $engine, PHP_VERSION, $pages, $documents, $postings, $runs, $rebuild),
            '',
            '| Language | Query | Text | Results on page | p50 ms | p95 ms | max ms | CPU ms | Queries |',
            '|---|---|---|---|---|---|---|---|---|',
        ];
        foreach ($results as $r) {
            $lines[] = sprintf('| %s | %s | `%s` | %d | %.1f | %.1f | %.1f | %.1f | %d |', $r['locale'], $r['kind'], $r['text'], $r['hits'], $r['p50_ms'], $r['p95_ms'], $r['max_ms'], $r['cpu_ms'], $r['queries']);
        }
        self::report('search-' . $engine . '.md', implode("\n", $lines));
    }

    /**
     * Writes a result file to `var/benchmark/`, and shows it unless it is the JSON for tools.
     */
    private static function report(string $name, string $text): void
    {
        $directory = dirname(__DIR__, 2) . '/var/benchmark';
        if (!is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }
        file_put_contents($directory . '/' . $name, $text . "\n");
        if (!str_ends_with($name, '.json')) {
            fwrite(STDERR, "\n" . $text . "\n");
        }
    }
}
