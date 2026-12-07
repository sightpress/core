# Performance baselines (H-2.0)

## What it does

A large test site and the tools that measure SightPress on it, so a change that makes pages slower or adds queries
shows up in numbers: a 10,000-page site in two languages with menus, media, people and every kind of block; a query
counter for integration tests; and a benchmark of render time and queries per page type. ADR-0096 has the baselines.

## Who uses it

Contributors to core. Nothing here is shipped to operators: no command, no setting.

## How to run it

- `composer benchmark`: builds the 10,000-page site (10,000 media items, 1,000 people; about two minutes on
  SQLite) and measures home, the page with every block, a page two levels down, a page in Portuguese, the list of
  500 pages, search, the sitemap, `llms.txt`, a Markdown alternate, a 404, and the admin dashboard, page list, page
  editor, media library and users table. Results in `var/benchmark/<engine>.md` and `.json`.
- `SIGHTPRESS_BENCHMARK_PAGES=2000` for a smaller site, `SIGHTPRESS_BENCHMARK_RUNS=3` for fewer requests per page
  type. `SIGHTPRESS_TEST_DATABASE_URL` runs it on MySQL, MariaDB or PostgreSQL, as for the integration suite.
- Each page type is measured with a new site container per request (as PHP-FPM serves it) and with one container
  kept (as a long-running worker would). CPU time is steadier than wall-clock time on a busy machine.
- In a test: `QueryCounter::attach($siteContainer)`, then `count()`, `queries()`, `ormCount()` and `shapes()`
  (statements with their literals taken out, the most repeated first, for N+1 checks).

## Code and tests

- `tests/Fixtures/LargeSite/` (`LargeSite::build()`, `BulkInsert`, `FixtureText`)
- `tests/Support/Queries/` (`QueryCounter` and its DBAL middleware)
- `tests/Benchmark/RenderTimeBenchmark.php` (suite `benchmark`, never in the default run)
- `tests/Integration/Performance/LargeSiteTest.php` (a 400-page copy, on every DB matrix engine)
