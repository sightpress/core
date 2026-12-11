# Area 1 — Tenant resolution and isolation

- Reviewed: 2026-12-09, H-1.2, core `main` after 0.6.0 (8889268), against [ADR-0094](../../adr/0094-threat-model-and-security-review-map.md) area 1.

## What was checked

- `SiteResolverMiddleware`: the site comes only from the request host through `SiteRepository::findByDomain()`;
  unknown or deleted host → 404, disabled → 503, archived → 410; only an enabled site gets a container.
- The request host: taken from `Host` (then `SERVER_NAME`) and lower-cased; `FileSiteRepository::findByDomain()` drops
  a trailing dot; `Site::DOMAIN_PATTERN` allows lower-case names without a port, so a forged host can only pick a
  domain that is already registered.
- `SiteRegistryFormat` and `SiteRegistryFile`: every key validated, a domain or id used twice is refused, `db_dsn` must
  be encrypted (`SecretBox`); writes are locked, backed up, written to a temporary file and renamed, and the opcache
  entry is invalidated.
- `SiteContainerFactory` and `SiteContainer`: one container per site, rebuilt when the `Site` changes and evicted after
  status, theme, language, storage and module changes; the connection, entity manager, filesystem, event dispatcher,
  `MediaUrlSigner` (site id in its key) and the Doctrine and direct-upload caches are per site.
- `SiteFilesystems`, `SiteStorage`, `SiteS3Storage`: local root `sites_dir/<site id>`; an S3 prefix may not contain
  `.` or `..`, and overlapping buckets and prefixes are refused by `site:storage:s3` and the purge command.
- `SessionStores` with `DatabaseSessionStore` (each site's own database), `RedisSessionStore` (`prefixFor()` the site
  id) and `FileSessionStore`; `SignIn` binds a signed-in session to the site (`SESSION_SITE`) and to a stamp of the
  password hash.
- `NoSiteConfiguredMiddleware`: the setup page only when the tenant has no site at all.
- `DomainName` and `TenantPolicies`: normalised names, IDN conversion, `isWithin()` needs a dot boundary.
- Links that leave the request (`ErasureMail`, `ExportReadyMail`, `PolicyText`, `DataExports`, `SeoFileHandler`,
  `PublicPageHandler` redirects) are built from the site's first domain, not from the request host.
- CLI `<site>` arguments resolve through `SiteRepository::find()`; commands are operator-only (area 3 table).

## What was found

- One finding in released code, reported privately; it is described here once the fixed release is out. It is shared
  with area 2.
- Defence-in-depth notes for the request's scheme and port and for long-running workers were passed on to H-1.4
  (trusted proxies) and H-1.9 (cache key).

## Tests added

- None in this area's pull request: the fix and its test go with the private report. Host handling is fuzzed by H-1.5
  and the cache key by H-1.9.
