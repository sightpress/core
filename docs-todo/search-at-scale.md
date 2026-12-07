# Search at scale (H-2.5)

## What it does

Site search answers in under 200 ms at the 95th percentile on a 10,000-page site in two languages, on SQLite,
MySQL, MariaDB and PostgreSQL. A benchmark checks it on every engine on every pull request, and fails when search gets
slower than that or when one of its database queries stops using an index. ADR-0098 has the numbers.

## Who uses it

Operators (what to expect, what to do after upgrading) and contributors to core (how to run the benchmark). Nothing
to set: there is no setting, command or route.

## For operators

- Upgrading runs two database migrations that replace the search indexes with ones that hold everything a search
  reads, and fill in a new column of the search words. On a large site they take a little while (they rebuild
  indexes on the search tables). No `site:search:reindex` is needed.
- Rebuilding the whole index (`site:search:reindex`, or after a change of the site's languages) on the 10,000-page
  test site (20,000 documents) takes under a minute on SQLite and two to five minutes on MySQL, MariaDB and
  PostgreSQL. The numbers per engine are in ADR-0098.
- The search rate limit is unchanged: 30 searches a minute per visitor, then a "Too many searches" page (HTTP 429).
- What the results are has not changed: the same pages, in the same order, with the same extracts.

## For contributors: running the benchmark

- `composer benchmark -- --filter SearchBenchmark` builds the 10,000-page site and asks the search page, through the
  whole app, for one word, several words, a phrase in quotes, a word no page has and words typed with accents, in
  British English and in European Portuguese, 20 times each with a new site container each time (as PHP-FPM serves
  it) and from a new visitor address each time (so the rate limit doesn't answer instead).
- It fails when any of them has a 95th percentile of 200 ms or more, when a search query on the search tables has
  no index to use (`EXPLAIN`; on PostgreSQL with sequential scans turned off), or when the 31st search in a minute
  from one visitor is not refused. It also times a full rebuild of the index.
- `SIGHTPRESS_BENCHMARK_PAGES=1000` and `SIGHTPRESS_BENCHMARK_RUNS=5` for a quick run;
  `SIGHTPRESS_TEST_DATABASE_URL` to run it on MySQL, MariaDB or PostgreSQL, as for the integration suite.
- Results: `var/benchmark/search-<engine>.md` and `.json` (times per query, queries per request, rebuild time) and
  `var/benchmark/search-plans-<engine>.txt` (the plan of every search statement).
- In CI: the `search benchmark on <engine>` jobs of the DB matrix workflow (every pull request, nightly, on demand),
  with the tables in the job summary and the files as an artifact.

## Code and tests

- `src/Search/DatabaseSearchBackend.php` (postings read from one index, scoring data by id or for the whole
  locale), `src/Search/Bm25f.php`, `src/Search/Analysis/TextAnalyzer.php`
- `src/Search/Migrations/Version20261207100000.php`, `Version20261207100100.php`
- `tests/Benchmark/SearchBenchmark.php`, `.github/workflows/db-matrix.yml`
- `tests/Unit/Search/DatabaseSearchBackendScaleTest.php`, `tests/Unit/Search/SearchWordHeadMigrationTest.php`
