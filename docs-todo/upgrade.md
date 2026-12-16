# Upgrade every site in one command (H-4.1)

## What it does

After Composer has put a new version of SightPress (or of a theme or module) in place, `bin/sightpress upgrade` takes
every site to it in one run: it checks the server, upgrades the site registry, puts each site that needs it in
maintenance mode, runs its database migrations and set-up, rebuilds its search index when the index format changed,
clears its page cache, publishes the themes' files, checks the assistant's help index, records the version in the
site's database and in its audit log, and ends maintenance mode. A second run with nothing new does nothing.

## Who uses it

Operators, at the command line (or in a deploy script). No permission inside SightPress: whoever can run
`bin/sightpress` can run it.

## Options

- `--dry-run`: lists what each site needs (its pending migrations by name) and changes nothing — not a row, not a file.
- `--yes`: says every site's database and files, `.env` and `config/` are backed up. Without it, `upgrade` stops after
  the checks with a reminder: there are no down migrations, and the way back is the backup (stage-7 gap 3; the
  *Back up and restore* page comes with H-4.3).
- `--site=<slug>`: only that site (the registry, theme files and cache folder are still done, once).
- `--skip-check`: goes on when `system:check` finds problems, for when the command line's PHP settings (upload
  limits …) differ from the web server's. PHP's version and extensions are always checked.
- `--stop-on-error`: stops at the first site that fails; the others wait in maintenance mode. Without it the other
  sites go on.

Exit codes: `0` done or nothing to do, `1` a site or a step failed, `2` wrong options or no `--yes`, `3` the checks found
a problem and nothing was changed.

## What people see

- Output is plain lines, one per step, each starting with the site's slug, and how long each site took: no tables,
  colours or spinners, so it reads well with a screen reader and in a log.
- A site whose step fails stays in maintenance mode (visitors get the maintenance page, H-4.2), the error says why,
  and running `upgrade` again after the fix finishes it. The other sites go on unless `--stop-on-error`.
- What it writes in each site's database: `upgrade.version`, `upgrade.from`, `upgrade.at` and `upgrade.fingerprint`
  in `site_settings`, and an audit record `site.upgraded` ("Upgraded SightPress from 0.7.2 to 0.8.0.", by the
  command line).
- The search index now has a format version (`search.index_format`); a release that changes the index raises it, and
  `upgrade` rebuilds the index only where it differs. Sites made before 0.8 have none, so their first upgrade rebuilds
  it once.
- The separate commands (`site:registry:upgrade`, `site:migrate --all`, `theme:publish-assets`,
  `site:search:reindex`, `site:cache:clear`, `cache:clear`) stay; *Update SightPress* may still name them.

## Maintenance flag

Kept in `var/maintenance/<slug>.json` when `session.store` is `files` (one server), otherwise as the `maintenance`
row of the site's `site_settings` table, so every app server sees it. H-4.2 adds `maintenance:on|off` and the page.

## Code and tests

- `src/Tenant/Upgrade/UpgradeCommand.php`, `Installation.php`, `SitePlan.php`, `UpgradeRecord.php`;
  `src/Site/Maintenance/`; `SearchIndex::FORMAT`; `SiteMigrator::pendingVersions()`;
  `SiteRegistryUpgrader::versions()`.
- `tests/Unit/Tenant/Upgrade/UpgradeCommandTest.php`; `tests/Integration/Site/UpgradeTest.php` upgrades a site made by
  SightPress 0.6.2 (`tests/Fixtures/upgrade/demo-0.6.sql`) and checks a dry run changes no row or file.
