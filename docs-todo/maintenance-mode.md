# Maintenance mode (H-4.2)

## What it does

While a site is in maintenance mode, every address of it answers a short page saying the site is being updated and
will be back shortly. `upgrade` (H-4.1) turns it on for each site it works on and off when the site is done; a site
whose upgrade failed stays in it. Operators can also turn it on and off by hand.

## Who uses it

- **Operators**: `bin/sightpress maintenance:on [--site=<slug>] [--message="…"] [--drain]` and
  `bin/sightpress maintenance:off [--site=<slug>]`. Without `--site`, every site that isn't deleted. Both are in each
  site's audit log (`site.maintenance_on`, `site.maintenance_off`, by the command line).
- **Visitors, crawlers, editors and admins** all get the same page: nobody can sign in or change anything while
  migrations run (stage-7 gap 2). There is no admin banner and no way round it.

## The page

- `503` with `Retry-After: 300`, `Cache-Control: no-store` and `X-Robots-Tag: noindex` (+ `<meta name="robots"
  content="noindex">`): search engines keep the page they have and come back; no CDN or page cache keeps it.
- Title and heading "<site name> is being updated", then "This website is being updated and will be back shortly.",
  the operator's `--message` as written (not translated), and "Try again in 5 minutes.". JSON clients get Problem
  Details with the same words.
- In the site's language (or the language in the address); the new texts are drafted in every language file and need
  review before Q-5.
- It is the error page design (system colours, light and dark, forced colours, reflows at 320 px; no script, no
  file to load), not the site's theme: the theme reads the site's database, which is being migrated. Checked with
  axe in `tests/A11y/maintenance.spec.ts`.
- No session starts and no cookie is set; the page cache is skipped (nothing kept from before is served), and
  `maintenance:off` clears the site's page cache, so the first visit after shows what the update changed.

## Several servers

- The flag is a row in the site's `site_settings` (`maintenance`) when `session.store` is `database` or `redis`, so
  every app server sees it on the next request. With `files` (one server) it is `var/maintenance/<slug>.json`.
- `--drain` writes `var/maintenance/drain` on **this server only**; the health check (`/.well-known/sightpress-health`,
  H-3) answers `503` while it exists, so a load balancer stops sending this server visitors. `maintenance:off` without
  `--site` removes it. Wiring the health location to the file is part of the H-3 web server configs.

## Code and tests

- `src/Site/Maintenance/SiteMaintenance.php`, `src/Http/MaintenanceMiddleware.php` (runs right after the site is
  found, before rate limits, the page cache and the session), `src/Http/Error/SiteInMaintenanceException.php`,
  `src/Site/Command/MaintenanceOnCommand.php`, `MaintenanceOffCommand.php`.
- `tests/Integration/Site/MaintenanceTest.php` (two app servers, page cache before and after),
  `tests/Unit/Site/Command/MaintenanceCommandsTest.php`, `tests/A11y/maintenance.spec.ts`.
