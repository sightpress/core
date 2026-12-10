# Page cache (H-2.1)

## What it does

Public pages are kept ready after their first visit, so the next visitor gets them without the site making them
again; they update by themselves the moment anything they show changes. Browsers always ask again and get a quick
"not modified" when nothing changed. ADR-0096.

## Who uses it

- **Visitors** get faster pages; nothing changes in what they see.
- **Site admins** (permission `cache.manage`, given to `admin`): *Site settings → Performance* says whether the
  cache is on and has a *Clear the page cache* button (recorded in the audit log). They normally never need it.
- **Operators**: `cache` in `config/tenant.php` and `site:cache:clear <site>`.

## What is kept, and what never is

- Kept: `GET`/`HEAD` of core's public pages (HTML and Markdown), sitemaps, `robots.txt`, `llms.txt`,
  `llms-full.txt`, "not found" and "gone" pages, and permanent redirects; module routes only with
  `cacheable: true` (module-interface 0.7).
- Never: anyone with a SightPress cookie (signed in, or "keep me signed in"), requests with a query string other than
  marketing ones (`utm_*`, `gclid`, `fbclid`, `msclkid`, `mc_cid`, `mc_eid`, …: left out of the key, analytics still
  reads them), members-only pages and sites, drafts and previews, pages that fill in `user.*` details, `/` on a site
  with several languages (it sends people to their language), anything that sets a cookie or says `private` /
  `no-store`, and search pages.
- The key: site, scheme, host, path, format (HTML or Markdown, and whether JSON is asked for), and the version of what
  is installed and of `config/tenant.php` and `config/sites.php`. Not the visitor's language (it is in the path).
- A visit from a campaign link (`?utm_source=…`) is answered from the cache when the plain address was kept, but never
  fills it, so nobody else ever gets a page or redirect made with someone's campaign parameters.
- Every hit gets a new CSP nonce; it is otherwise byte for byte the page a fresh render gives.

## Security review (H-1.9)

ADR-0108 lists what was tested: headers a cache could be tricked with (`X-Forwarded-Host`, `X-Original-URL`,
`Accept-Language`, method overrides), addresses that look like files (`/account/profile.css`), cookies and
personal details, two sites of one tenant, and the contact form on a cached page. Each case sends the attack, then a
normal visit, and checks the visitor gets the fresh page. For operators: a proxy or CDN in front should not cache
anything SightPress doesn't mark `public`, and should pass the `Host` header through unchanged.

## When pages update

- At once, before the change's request returns, on every server that shares the store: publishing, unpublishing and
  every workflow step (scheduled ones too), moving, deleting, restoring, a changed title, address, summary, picture
  or visibility (whole site); a new text of a published page (that page and `llms-full.txt`); menus, settings and
  the site profile, themes and colours, features on or off, languages, redirects, media changed or deleted (whole
  site); a module's own purges.
- At the latest after `cache.ttl` (one hour by default).
- Browsers: `Cache-Control: public, max-age=0, must-revalidate` and an `ETag`; a CDN only gets `s-maxage` when
  `cache.shared_max_age` is set.

## Settings (`config/tenant.php`)

```php
'cache' => [
    'enabled' => true,          // the page cache; the read cache is always on
    'store' => 'database',      // files (one server), database or redis; default: the same as session.store
    'ttl' => 3600,              // 60 … 45,000 seconds (half the life of a contact form's token)
    'shared_max_age' => 0,      // seconds a CDN in front may keep a page, 0 … 3,600
],
```

`redis` uses `CACHE_REDIS_DSN`, else `SESSION_REDIS_DSN`. Checked at boot. A store that can't be reached never breaks a
page: nothing is cached and the log says why. `schedule:run` removes expired entries once a day (03:17 UTC).

## Read cache

Settings (and the site profile), menus for signed-out visitors, which features are on, redirect lookups and
permissions are read from the read cache, in the same store; a warm request reads none of them from the database.
Any change drops them on every server at once. Modules use the same cache (`ReadCache`, module-interface 0.7).

## Analytics

A page answered from the cache is counted exactly like one made fresh (path, language, referrer, campaign from
`utm_*` / `ref`, bots apart), after the response is sent. A hit reads nothing from the database before it is sent with
the `files` store, and only the store's tag versions with `database`; it is ready in a few milliseconds.

## CLI

`bin/sightpress site:cache:clear <site>`: clears the site's page and read caches on every server; audit log entry by
the command line.

## Accessibility

*Settings → Performance*: one heading per section, plain words, a real `<form>` with a button (works without
JavaScript), the result in the status message; keyboard tested, no axe violations in light, dark, forced colours and
at 320 px.

## Code and tests

- `src/Cache/` (`PageCacheMiddleware`, `PageCache`, `CachePools`, `SitePageCachePurger`, `SiteReadCache`,
  `PurgeOnChange`, `CacheModule`, `Command/ClearPageCacheCommand`, `Http/PerformanceSettingsHandler`), the page
  purges in `src/Page/PageCachePurge.php`, `src/Tenant/TenantCache.php`, migration `cache_tags`
- `tests/Integration/Cache/PageCacheFlowTest.php`, `tests/Unit/Cache/`, `tests/A11y/performance-settings.spec.ts`
