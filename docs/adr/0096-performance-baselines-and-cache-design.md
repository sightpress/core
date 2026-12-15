# 0096 — Performance baselines and the cache design

- Status: Accepted
- Date: 2026-12-07

## Context

`0.7.0` makes SightPress fast without anyone having to tune it (H-2): public pages from a full-page cache that is
purged the moment content changes (H-2.1), settings and menus read from a cache (H-2.3), a query budget for every
page type (H-2.4), search under 200 ms on a 10,000-page site (H-2.5). None of that can be shown without numbers from
before, on a site large enough to show where the time goes. A cache also needs a store, and with more than one app
server the obvious store (files) is wrong: a purge on one server leaves old pages on the other.

## Decision

### Measuring (H-2.0)

- **Large site fixture** (`tests/Fixtures/LargeSite`, test-only, never a command shipped to operators: one more
  command would be one more piece of the frozen CLI). It starts like `site:create --with-demo-content` in British
  English and European Portuguese (the page with every kind of block, starter pages, demo media, accounts, menus) and
  then writes pages, media and people straight through DBAL in multi-row inserts: 20 sections, the first (*Events*)
  listing its 500 pages, the rest one or two levels down, each page in both languages with a rotation of block kinds;
  one page in fifty for members only and one in fifty a draft; six sections with five pages each in the main menu and
  six in the footer; the search index rebuilt. The same arguments always build the same site. 10,000 pages build in
  about two minutes on SQLite.
- **Query counter** (`tests/Support/Queries/QueryCounter`, test-only): a DBAL driver middleware swapped into a site
  container's connection. It records every executed statement and groups them by shape (literals taken out) for N+1
  checks, and tells ORM loads from DBAL reads.
- **Benchmark** (`tests/Benchmark`, its own PHPUnit suite, not in the default run, no PHPBench dependency):
  `composer benchmark` builds the 10,000-page site (10,000 media items, 1,000 people) and measures each page type
  seven times with a new site container per request, as PHP-FPM serves it, and seven times with one container kept,
  as a long-running worker would. Results go to `var/benchmark/<engine>.json` and `.md`. Times are wall-clock and
  CPU time through the whole kernel, without a web server; CPU time is steadier on a busy machine.
- `LargeSiteTest` builds a 400-page copy in the integration suite, so a change that breaks the fixture fails on every
  engine of the DB matrix.

### Baselines

10,000 pages (10,000 media items, 1,000 people), SQLite, PHP 8.5, one developer machine (WSL 2),
`APP_ENV=production`, median of seven requests with a new site container each. The query counts were the same in
both runs; the times were within 10 % for every page type but the 404, which takes about 6 ms and moved by 1 ms.

| Page type | Status | Wall ms, run 1 / run 2 | CPU ms (run 2) | Queries | Same statement, most | ORM statements | Queries, container kept |
|---|---|---|---|---|---|---|---|
| home | 200 | 37.2 / 35.1 | 20.0 | 26 | 18 | 6 | 5 |
| page with every block | 200 | 122.9 / 126.4 | 108.8 | 33 | 17 | 14 | 11 |
| page two levels down | 200 | 40.7 / 40.0 | 25.1 | 26 | 15 | 9 | 7 |
| page in Portuguese | 200 | 43.9 / 41.6 | 25.6 | 26 | 15 | 9 | 7 |
| page list of 500 | 200 | 106.4 / 109.2 | 91.7 | 27 | 15 | 10 | 8 |
| search | 200 | 259.7 / 257.5 | 245.3 | 18 | 9 | 4 | 7 |
| sitemap | 200 | 26.8 / 26.7 | 11.6 | 9 | 7 | 0 | 1 |
| llms.txt | 200 | 25.2 / 26.6 | 10.8 | 9 | 7 | 0 | 1 |
| Markdown alternate | 200 | 23.3 / 23.3 | 8.0 | 12 | 8 | 2 | 2 |
| not found (404) | 404 | 5.5 / 6.5 | 6.4 | 10 | 7 | 2 | 2 |
| admin dashboard | 200 | 32.8 / 33.9 | 19.2 | 55 | 38 | 8 | 15 |
| admin page list | 200 | 4187.7 / 4241.9 | 4122.4 | 14 | 7 | 4 | 5 |
| admin page editor | 200 | 4085.7 / 4243.9 | 4046.6 | 49 | 17 | 27 | 21 |
| admin media library | 200 | 37.0 / 36.0 | 21.3 | 15 | 7 | 3 | 6 |
| admin users table | 200 | 194.3 / 209.6 | 188.5 | 14 | 6 | 4 | 6 |

What they show, and the task that answers each:

- Every public page runs 26–33 queries of which up to 18 are the same statement shape: settings, menus and the
  profile read one by one on every request (H-2.3, then H-2.4's budgets).
- The admin page list and the page editor take over 4 s and the users table 200 ms: they load every page or person,
  so they grow with the site (H-2.9). The dashboard runs 55 queries, 38 of them one statement (H-2.4).
- Search takes about 260 ms, over the 200 ms budget (H-2.5).
- With the container kept between requests most reads are memoised already; with PHP-FPM nothing is, so the budgets
  of H-2.4 are set on the fresh-container numbers.

### Before → after (stage close, 2026-12-15)

The same benchmark on `main` after H-2.1 … H-2.9 (core 0.7.1): 10,000 pages, SQLite,
PHP 8.5, the same developer machine, `APP_ENV=production`, median of seven requests with a new site container each,
measured without the page cache (every request renders the page).

| Page type | Wall ms, before → after | CPU ms, before → after | Queries, before → after | Queries with the container kept, before → after |
|---|---|---|---|---|
| home | 35.1 → 22.5 | 20.0 → 9.0 | 26 → 4 | 5 → 2 |
| page with every block | 126.4 → 86.3 | 108.8 → 73.5 | 33 → 11 | 11 → 6 |
| page two levels down | 40.0 → 24.4 | 25.1 → 11.2 | 26 → 7 | 7 → 4 |
| page in Portuguese | 41.6 → 24.8 | 25.6 → 11.5 | 26 → 7 | 7 → 4 |
| page list of 500 | 109.2 → 77.9 | 91.7 → 64.8 | 27 → 8 | 8 → 5 |
| search | 257.5 → 105.9 | 245.3 → 93.1 | 18 → 7 | 7 → 7 |
| sitemap | 26.7 → 28.5 | 11.6 → 15.3 | 9 → 1 | 1 → 1 |
| llms.txt | 26.6 → 26.0 | 10.8 → 13.1 | 9 → 1 | 1 → 1 |
| Markdown alternate | 23.3 → 19.8 | 8.0 → 6.6 | 12 → 3 | 2 → 2 |
| not found (404) | 6.5 → 5.0 | 6.4 → 5.0 | 10 → 2 | 2 → 2 |
| admin dashboard | 33.9 → 29.3 | 19.2 → 15.5 | 55 → 15 | 15 → 14 |
| admin page list | 4241.9 → 26.3 | 4122.4 → 13.6 | 14 → 10 | 5 → 8 |
| admin page editor | 4243.9 → 371.0 | 4046.6 → 358.3 | 49 → 20 | 21 → 10 |
| admin media library | 36.0 → 28.4 | 21.3 → 14.6 | 15 → 7 | 6 → 6 |
| admin users table | 209.6 → 28.0 | 188.5 → 14.8 | 14 → 9 | 6 → 8 |

- Every public page now runs 4–11 queries instead of 26–33; the settings, menu and profile reads come from the read
  cache (H-2.3). The dashboard went from 55 queries to 15.
- The admin page list and page editor no longer load every page (H-2.9): the list takes about 26 ms instead of 4.2 s
  and the editor about 0.37 s instead of 4.2 s.
- Search is within its 200 ms budget: 106 ms on the search page, and a p95 of 21–156 ms across the benchmark's
  queries in English and Portuguese (H-2.5).
- Served from the page cache, a page is ready to send in about 1.1–1.3 ms with one query before sending. The
  sitemap and `llms.txt` of a 10,000-page site take 8–10 ms from the cache, because their bodies are large, so the
  5 ms budget for a hit (checked by this benchmark, which the DB matrix doesn't run) isn't met for them at this size.
  The first hit of the Portuguese home page also took 5.6 ms in one of two runs (1.4 ms in the other).

### Cache hits (H-2.2)

1,000 pages, SQLite, `database` store, median of five requests, each with a new site container and new cache pools
(as PHP-FPM serves it), on a busy machine: every public page type kept in the cache is ready to send in **1.9–3.7 ms**
with **one** query before sending (the store's read of the entry's tag versions; none with the `files` store). Analytics
records the hit after the response is sent (26–32 ms of work the visitor doesn't wait for), with the same row a fresh
render gives (`tests/Integration/Cache/AnalyticsOnCacheHitsTest`). `/` on a site with several languages is never kept
(it sends people to their language, D55); its other languages are. The benchmark fails if a hit takes 5 ms or more.

### Where the caches live (gap 4)

One setting decides where the page cache, the read cache (H-2.3) and, from H-1.4, the rate limits live:
`tenant.cache.store`, which by default follows `session.store`, because an operator who has already said "sessions
are shared" has said what is shared between their servers:

| `cache.store` | Page and read cache | Purges reach | A cache hit costs |
|---|---|---|---|
| `files` | files in `var/cache/page/<site>`, tags in files | one host only (as files sessions are) | no query |
| `database` | entries in files on each host; tag versions in the site's database (`cache_tags`) | every host: a purge bumps the tag's version in the database and every host's entries with the old version stop matching | one indexed read of the entry's tag versions |
| `redis` | entries and tags in Redis (`CACHE_REDIS_DSN`, else `SESSION_REDIS_DSN`) | every host | one round trip to Redis |

Symfony Cache's tag-aware adapters do the work (`FilesystemTagAwareAdapter`, `TagAwareAdapter` over a
`FilesystemAdapter` and a `DoctrineDbalAdapter`, `RedisTagAwareAdapter`); nothing new for operators to install, and
Redis stays optional. Every entry also carries a `site` tag, so "purge the whole site" is one tag version bump on
every store; that is the cross-server fallback the gap asked for, without a separate generation number.

### The page cache (H-2.1)

- **What is stored:** `GET` and `HEAD` without a session cookie, to a route that says it is cacheable (core's public
  pages, the Markdown alternates, sitemaps and `llms.txt`; module routes only with `cacheable: true`, MI-0.7), with
  no query string apart from marketing ones that no page reads (`utm_*`, `gclid`, `fbclid`, `mc_cid`, `mc_eid`), which
  are left out of the key but stay on the request, so analytics still reads them (H-2.2). Only `200`, `301`, `404`
  and `410` responses that are marked `public`, set no cookie and vary on nothing but `Accept`. Never a members-only
  site, a page for members only, a draft or preview (those need a session), a page that fills in `user.*` details,
  or `/` on a multilingual site (it redirects on `Accept-Language`, D55).
- **Key:** site id, scheme, host, path, format (HTML, Markdown, XML, text, from the path and `Accept`) and the
  deployment's version (core, theme and module packages), not the visitor's language: a page's language is in its
  path (D54).
- **A hit is a fresh render:** stored bodies keep a marker where the request's CSP nonce was, and every hit gets a
  new nonce; the security headers are added around the cache as for any response. Integration tests compare every hit
  with a fresh render byte for byte, nonce aside.
- **Tags and purges:** each response is tagged `site` and with what it shows (`page:<id>` for its page, `menu:<name>`
  for its menus, `module:<id>` for a module route, a module's own tags). Changes that move pages around or show on
  every page purge the whole site: publishing, unpublishing, scheduled steps, deleting, moving, a changed title,
  address or summary, menus, settings and the site profile, themes and colours, modules on or off, languages,
  redirects, media replaced or deleted. A content-only save of a published page purges `page:<id>` and the files that
  list every page (`llms-full.txt`). Purges happen inside the request that made the change, before it returns.
- **Browsers and CDNs (gap 6):** pages say `Cache-Control: public, max-age=0, must-revalidate` with an `ETag`, so
  browsers ask again every time and get a cheap `304`; `s-maxage=60` is added only when `tenant.cache.shared_max_age`
  says a shared cache is in front, so a CDN is at most that far behind. The app's own cache is purged at once.
- **Forms:** the contact form's stateless token (GD-6) lasts 25 hours; `cache.ttl` (default one hour) may be at most
  half of that, checked at boot, so a page cached at the end of its life still posts.
- **Settings:** `tenant.cache` = `enabled` (default `true`), `store` (`files`, `database`, `redis`; default
  follows `session.store`), `ttl` (seconds, 60 … 45,000, default 3,600), `shared_max_age` (seconds, default 0).

### Data caches (H-2.3, gap 7)

What is read through the read cache (in the same store as the page cache, so purges reach every server):

- **Site settings**, and with them the site profile and the module settings that live there (assistant, text
  messages, privacy): `CachedSiteSettings` reads all of them in one query into one entry; a write that changes a value
  drops it and purges the page cache, whoever writes (a screen, a command, a job).
- **Menus** for signed-out visitors, per language (`PublicMenus`); signed-in people get theirs fresh.
- **Which features are on** (`SiteModuleStore`), read while the site container is built; a database that can't be read
  is never kept.
- **Redirect lookups** (`PageRedirects::find()`), including "there is none"; every write drops them.
- **Permissions** of signed-in people (`RoleRepository::permissionNamesOf()`), at most ten minutes and dropped by any
  change to roles.

Block types and variants come from code, not the database, so there is nothing to cache. The current user, site and
permissions are read once per request already (checked with the query counter on the admin screens).

One PSR-6 read-through cache per site, in the same store, in front of the settings, menus, the site profile, block
types and variants, role permissions and redirects, whatever their storage; purged by the same events as the page
cache and on every write through the same service, so a write then a read never sees old data. Per-request
memoisation for the current user, site and permissions. Doctrine's second-level cache only if the baselines show ORM
entity loads on public pages that the read cache doesn't cover; they show 6–14 ORM statements per page, all page and
translation loads, which the page cache answers anyway, so none is added in `0.7.0`.

### Query budgets (H-2.4)

`tests/Integration/Performance/QueryBudgetTest` asks for each page type and admin screen as PHP-FPM serves it, on a
400-page copy of the large site and on every engine of the DB matrix: cold (read cache empty) and warm. A request
fails when it runs more statements than its budget, or the same statement shape more than five times
(`tests/Support/Queries/QueryBudget`; the cache store's reads of its tag versions count towards the budget but not as
repeats). A loop that loads authors one by one fails the check. Budgets (cold / warm), measured + 2:

| Page | Budget | | Page | Budget |
|---|---|---|---|---|
| home | 18 / 8 | | not found | 11 / 5 |
| page with every block | 25 / 15 | | admin dashboard | 25 / 19 |
| page two levels down | 21 / 11 | | admin page list | 19 / 13 |
| page in Portuguese | 21 / 11 | | admin page editor | 28 / 22 |
| page list | 22 / 12 | | admin media library | 16 / 10 |
| search | 19 / 8 | | admin users table | 16 / 10 |
| sitemap, `llms.txt` | 10 / 4 | | Markdown alternate | 12 / 6 |

Fixed on the way: the page editor looked media files up once per block for its pickers, previews and publish check
(16 times on the page with every block); the files of the whole page are now looked up once, and
`MediaRepository::files()` doesn't ask again for files the request already loaded (38 → 20 queries warm).

H-1.4 raised search's budget from 19 / 8 to 21 / 10: its rate limit is now counted in the site's database (a read
and an update, ADR-0102) instead of a file on each server.

H-2.9 raised the admin page list's budget from 15 / 9 to 19 / 13 (a long level 21 / 15, filtered 20 / 14): the list
used to load every page in one statement, which took over 4 s on the large site. It now reads one level or one
screenful at a time, which takes a few statements more but the same number on any size of site: the count, the
pages, their translations, how many pages are under each, their writers and the home page. The other admin screens
H-2.9 added to the test (the editor's *Move to* search, a page with 200 blocks, *Start a new page* with a search,
the second screenful of media and people) stay within the budgets of their screens. `AdminAtScaleTest` runs the
same budgets on 2,000 pages, 2,000 files and 300 people.

### Lighthouse budgets (H-2.7, gap 9)

`tests/A11y/lighthouse-budgets.spec.ts` runs Lighthouse on every kind of public page of the demo site (home, the page
with every block, a page under it, the three layouts, search results, contact) as an operator serves it: the
skeleton's nginx, PHP-FPM and production mode. Each page runs three times on Lighthouse's mobile and desktop settings
and the median run (Lighthouse's `computeMedianRun`) must meet the budgets; the a11y workflow uploads each median
report and a summary as the `lighthouse` artifact.

| Budget | Value | Measured (default theme) |
|---|---|---|
| Performance | ≥ 90 | 100 on every page |
| Accessibility, SEO | 100 | 100 (search results: `noindex` and no description on purpose, every other SEO audit passes) |
| Best practices | ≥ 95 | 100 |
| Largest Contentful Paint | < 2.5 s | 1.1 s mobile, 0.5 s desktop at most |
| Cumulative Layout Shift | < 0.1 | 0.043 mobile, 0 desktop at most |
| Total Blocking Time | < 200 ms | 0–1 ms |
| Transfer per page (KB) | HTML 30, CSS 40, JS 30, fonts 150, pictures 300, total 500 | 8, 13, 8, 0, 35 (99 on desktop), 153 at most |

A 2 MB picture without a size on the home page fails it (performance 75, LCP 10.9 s, pictures 1,951 KB), as the
canary of H-2.7 asks. Desktop layout shift was over 0.1 on every page until the default theme's menu script stopped
moving the header (theme-default #15).

Lighthouse measures no INP in a lab run (it needs real interactions), so Total Blocking Time stands in for it, and
`tests/A11y/interaction-timing.spec.ts` makes the interactions and reads the browser's Event Timing entries, as INP
does: the main menu's submenu button and typing a search on the public site, typing in the page editor's fields
(the description's live count) and choosing a block type. The slowest interaction must take under 200 ms on the CI
runner. Adding, moving and removing blocks go to the server and come back as a new page, so the page's query budget
covers them. Field INP is left to operators: no analytics script measures it (D49, D51).

## Consequences

- Performance work has a fixture and a counter that integration tests and the DB matrix use, and the budgets of
  H-2.4 are tests on the same numbers.
- A single host with files and SQLite stays a supported, fast setup with no query on a cache hit; two hosts need the
  `database` or `redis` store, which they need for sessions already.
- Rate limits (H-1.4) follow the same store choice, so the shared-store decision is made once.
- The fixture writes rows behind the ORM's back: it must follow schema changes (new non-null columns) like any
  migration test.
