# 0098 — Search at scale

- Status: Proposed
- Date: 2026-12-07

## Context

H-2.5 asks for the search page to answer in under 200 ms at the 95th percentile on the 10,000-page site of H-2.0
(ADR-0096), on every engine SightPress supports, for every kind of query in every language the site analyses, with
the rebuild time of the index recorded, the indexes and query plans checked, and the search rate limit still in
force. ADR-0096 measured the search page at about 260 ms on SQLite (`library garden`, one run, a laptop).

Site search (ADR-0011, ADR-0035) keeps an inverted index in the site database (`search_document`, `search_posting`,
`search_word`), written and read with the DBAL QueryBuilder only, and scores in PHP (BM25F, a small boost for newer
documents). The fixture is a hard case for it: its text comes from a vocabulary of 80 words per language, so a
common word such as *library* is on about 70 % of the 9,800 documents of a language, and a three-word query reads
about 25,000 postings.

## Decision

### What is measured

`tests/Benchmark/SearchBenchmark.php` (suite `benchmark`, never in the default run) builds the 10,000-page site and
asks the search page, through the whole kernel with a new site container per request (as PHP-FPM serves it), for
five kinds of query in both analysed languages, 20 times each after one warm-up request:

| Kind | en-GB | pt-PT |
|---|---|---|
| one word | `library` | `biblioteca` |
| several words | `library garden tickets` | `biblioteca jardim bilhetes` |
| phrase | `"walking tour"` | `"fim de semana"` (with a stop word) |
| no result | `zeppelin` | `zepelim` |
| accented | `Múseum gárden` (accents folded away) | `exposição coleção` |

Each request comes from its own client address, so the search rate limit (30 a minute per client) never answers in
place of search; a separate test sends 31 searches from one address and expects the 31st to be refused with 429.
Search has no phrase operator: quotes are ignored and the words must all be there, so the phrase queries measure
the "every word" path with the extracts of two words.

The benchmark fails when any query's p95 (nearest rank) is 200 ms or more, or when a statement a search runs on the
search tables has no index to use (below). It records the p50, p95, maximum, CPU time and queries per request, and
the time of a full rebuild (`SearchIndex::reindex()`, as `site:search:reindex` runs it), in
`var/benchmark/search-<engine>.{md,json}` and the plans in `search-plans-<engine>.txt`.

The DB matrix workflow runs it on every pull request, nightly and on demand, in a `search benchmark on <engine>` job
per engine (SQLite, MySQL 8.4, MariaDB 11.8, PostgreSQL 18; 30-minute timeout, separate from the integration
jobs), with the results in the job summary and as an artifact. A job takes 2–9 minutes, most of it building the
site.

### What made search slow

With the query counter and timings inside the back-end on the laptop (SQLite, `library garden tickets`), the time
went, roughly: a third reading postings joined to their documents (25,000 rows of eight columns; on SQLite the
lengths and dates sit after the body in each row, so every lookup walked the body's overflow pages), a third building
PHP arrays from them (a DBAL date conversion per document) and scoring (a closure-based sort, the IDF worked out
again for every document), and the rest the average lengths (read from every row of the locale) and the extracts
(ICU's word breaker made again for every text, about 0.5 ms each, 30 times a page).

### What changed

The index (migrations `Version20261207100000` and `Version20261207100100`):

- `search_posting_lookup_idx (term, document_id, part, frequency)` replaces `(term, document_id)`: a query's postings
  are read from the index alone.
- `search_document_scoring_idx (locale, visibility, title_length, summary_length, body_length, updated_at, id)`
  replaces `(locale, visibility)`: the average lengths and what scoring needs of the documents come from the index
  alone.
- `search_word.head` (the first two characters of the word) and `search_word_head_idx (locale, head, word, term)`:
  the longer words the last word of a query starts are found by equality on the head and then `LIKE`. `LIKE 'ab%'`
  alone can't use an index on SQLite (case-insensitive `LIKE`) nor on PostgreSQL outside the C collation, so it read
  every word of the locale. The second migration fills the head in with the platform's substring expression; no
  reindex is needed.

The back-end (`DatabaseSearchBackend`, still QueryBuilder only):

- Postings are read without a join (`term IN (…)`), then the scoring data of the documents they point to: by id
  (in chunks of 500) when they are fewer than a quarter of the locale's documents, otherwise all of the locale's
  (and visibility's) documents in one index range, which reads fewer entries than as many lookups. One more query
  per search with results (19 instead of 18 on the page).
- Less PHP per row and per document: numbered columns, casts instead of calls, each day's date converted by DBAL
  once and the time of day added, the IDF worked out once per term (`Bm25f`), one `array_multisort` instead of a
  comparison closure, a flat loop for "has every word".
- `TextAnalyzer` keeps its ICU word breaker and the normalised form of each word it has seen (as it already kept
  stems), which also speeds up indexing.

Results are the same: the same documents, scores, order and extracts (checked on the 10,000-page index with a hash of
the total, every hit's id, score and matched words for each query, and by the unchanged unit and integration tests).
One edge moves: `MAX_CANDIDATES` (50,000 postings) now caps postings read before the locale and visibility filter,
not after; it only matters for a query whose words have more than 50,000 postings, where the cut was already
arbitrary.

### Results

GitHub-hosted runners, PHP 8.5, 10,000 pages (19,598 documents, 1,364,523 postings), p95 in ms. Runners differ a lot
from one job to the next (the same code ran up to twice as slow in another run), so each cell has two runs of the
same commit: the benchmark on the old code (first commit of the pull request) and on the new.

| Engine | Query | Before (2 runs) | After (2 runs) |
|---|---|---|---|
| SQLite | en-GB one word | 56 / 116 | 51 / 61 |
| | en-GB several words | 109 / 186 | 86 / 93 |
| | en-GB phrase | 81 / 156 | 92 / 118 |
| | en-GB no result | 6 / 10 | 9 / 13 |
| | en-GB accented | 86 / 155 | 78 / 80 |
| | pt-PT one word | 64 / 121 | 64 / 72 |
| | pt-PT several words | 100 / 192 | 91 / 112 |
| | pt-PT phrase | 125 / 220 | 104 / 162 |
| | pt-PT no result | 7 / 11 | 9 / 11 |
| | pt-PT accented | 93 / 170 | 79 / 96 |
| MySQL 8.4 | en-GB one word | 119 / 118 | 63 / 107 |
| | en-GB several words | 201 / 191 | 95 / 123 |
| | en-GB phrase | 154 / 178 | 79 / 103 |
| | en-GB no result | 9 / 10 | 10 / 14 |
| | en-GB accented | 158 / 170 | 78 / 106 |
| | pt-PT one word | 139 / 135 | 71 / 88 |
| | pt-PT several words | 210 / 212 | 98 / 128 |
| | pt-PT phrase | 201 / 236 | 110 / 136 |
| | pt-PT no result | 10 / 12 | 9 / 15 |
| | pt-PT accented | 165 / 190 | 82 / 111 |
| MariaDB 11.8 | en-GB one word | 194 / 119 | 36 / 44 |
| | en-GB several words | 185 / 182 | 53 / 84 |
| | en-GB phrase | 167 / 129 | 47 / 65 |
| | en-GB no result | 10 / 7 | 9 / 9 |
| | en-GB accented | 160 / 131 | 52 / 64 |
| | pt-PT one word | 122 / 89 | 45 / 56 |
| | pt-PT several words | 237 / 173 | 55 / 80 |
| | pt-PT phrase | 205 / 160 | 58 / 87 |
| | pt-PT no result | 10 / 8 | 8 / 9 |
| | pt-PT accented | 176 / 127 | 54 / 71 |
| PostgreSQL 18 | en-GB one word | 119 / 4,435 | 82 / 57 |
| | en-GB several words | 157 / 173 | 121 / 78 |
| | en-GB phrase | 146 / 170 | 106 / 71 |
| | en-GB no result | 19 / 28 | 28 / 24 |
| | en-GB accented | 149 / 171 | 104 / 67 |
| | pt-PT one word | 128 / 140 | 91 / 62 |
| | pt-PT several words | 181 / 194 | 118 / 82 |
| | pt-PT phrase | 190 / 222 | 128 / 84 |
| | pt-PT no result | 19 / 34 | 29 / 21 |
| | pt-PT accented | 154 / 178 | 123 / 73 |

Before, five of the eight runs had a query over budget (MySQL in both runs, MariaDB in the first, PostgreSQL and
SQLite in the second); after, every query of every engine is under 200 ms in both runs, the slowest at 162 ms
(SQLite, a slow runner). A third run after (the commit with this ADR) had its slowest query at 97 ms on SQLite, 70 ms
on MySQL, 111 ms on MariaDB and 150 ms on PostgreSQL. The no-result page (16 queries, no postings) is the page around search, unchanged; its spread shows the
runners' spread. On the developer laptop of ADR-0096 (a 15 W i7-8565U under load from other work, three to four
times slower than a runner) the back-end alone on the same index went from 135–260 ms to 72–165 ms for the queries
with results, with the same results.

Full rebuild of the index (20,000 documents), seconds, two runs before and three after: SQLite 26 / 43 before,
33 / 45 / 41 after; MySQL 152 / 161 before, 157 / 223 / 94 after; MariaDB 129 / 80 before, 82 / 118 / 122 after;
PostgreSQL 130 / 330 before, 328 / 177 / 347 after. The spread between runs is mostly larger than any change: on the
server engines a rebuild is one `INSERT` per posting (1.36 million round trips), which the QueryBuilder-only rule of
the search module keeps as it is. PostgreSQL may have become slower to rebuild (two of three runs over 300 s, one of
two before): its posting index is now twice as wide. That is the price of index-only reads, paid in the background. On the
laptop, where analysing the text weighs more, a 1,000-page rebuild went from 9.5 s to 6.0 s (the reused word breaker
and normalised words). A rebuild runs in the background (`schedule:run`).

### What `EXPLAIN` showed

The test runs `EXPLAIN` (SQLite: `EXPLAIN QUERY PLAN`) on every `SELECT` a search runs on the search tables, with the
values it ran with, after `ANALYZE` (PostgreSQL: `VACUUM ANALYZE`), and fails on a whole-table read (SQLite `SCAN`,
MySQL/MariaDB type `ALL` or `index`, PostgreSQL `Seq Scan`). PostgreSQL rightly reads a table whole when a
statement wants a large part of it, so there the check runs with `enable_seqscan = off`: a statement that still reads
the table whole has no index it could use. The plans PostgreSQL chooses by itself are recorded too.

- Before: PostgreSQL read `search_word` whole for the prefix lookup (`LIKE` can't use the index there), and hashed
  all 9,600 documents of the locale (`Seq Scan on search_document`) for each posting join and for the averages.
  Without fresh statistics it once chose a plan for `library` that took 4.4 s per search (the 4,435 ms above).
  SQLite found the prefix by locale only and filtered every word of the locale; it looked documents up by primary
  key, reading each row past its body.
- After, on every engine: postings by an index-only range on `search_posting_lookup_idx`; averages and scoring data
  by an index-only range on `search_document_scoring_idx` (SQLite `USING COVERING INDEX`, MySQL/MariaDB
  `Using index`, PostgreSQL `Index Only Scan`); the prefix by `search_word_head_idx` on (locale, head); the ten hits
  of a page by primary key. No statement reads a table whole, on PostgreSQL even with sequential scans allowed.

## Consequences

- Search stays under budget on every engine with room to spare (40 ms on the slowest runner seen, much more on the
  others), and a change that makes it slower, or drops an index it needs, fails the DB matrix on that engine.
- The work of a query still grows with the number of postings of its words: on a site where one word is on far more
  than 10,000 pages, the cap of 50,000 postings is what bounds it. A word on most pages of a real site is usually a
  stop word, which is never indexed.
- Upgrading rebuilds three indexes of the search tables and adds a column; on a large site that takes a moment but
  needs no reindex.
- A rebuild on a server engine is bound by one `INSERT` per posting. A multi-row insert would cut it a lot, but needs
  SQL the QueryBuilder can't build; that is left for when rebuild time matters (a site much larger than this one).
- The benchmark adds four jobs of 2–9 minutes to the DB matrix. Runners vary up to twice in speed between jobs; if
  that ever makes the 200 ms budget flaky, the first thing to look at is the no-result time of the same run, which
  shows how fast the runner was.
