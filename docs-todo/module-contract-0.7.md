# Module contract 0.7: the cache (MI-0.7)

## What it does

`module-interface` 0.7 lets a module's public pages be kept in the page cache, tag them with what they show, purge
them when that changes, and read its settings and lookups through a per-site read cache. Nothing a module renders is
cached unless its route says so. ADR-0097.

## Who uses it

Module developers. Nothing for site admins to set.

## The contract

- `Route(…, cacheable: true)`: only a public `GET` route (no `permission`, not under `/admin`). Core never stores an
  answer to someone signed in, one that sets a cookie or says `private` / `no-store`, or one to a request with a
  query string; it adds `module:<id>` to every response of the route.
- `CacheTags::of($request)->add('acme_event:42')`: tags of one response (`kind:id`). Helpers `CacheTags::page(12)`,
  `menu('main')`, `module('acme.events')`.
- `PageCachePurger` (site container): `purgeTags(...)`, `purgeSite()`; at once, on every server sharing the store.
- `ReadCache` (site container): `get($module, $key, fn () => …, $tags, $ttl)`, `delete($module, ...$keys)`,
  `clear($module)`. Never personal data.
- Event `PageCachePurged`: the tags purged, or the whole site, and the admin who cleared it.

## Example

The fixture module in core (`tests/Fixtures/modules/acme-events`): `/events` is cacheable and tagged
`acme_event:list`; adding an event deletes the read cache entry and purges that tag.

## Code and tests

- `module-interface`: `src/Cache/`, `src/Event/PageCachePurged.php`, `tests/Unit/Contract/CacheContractTest.php`
- core: `src/Cache/`, `src/Http/RouteInstaller.php`, `tests/Integration/Cache/PageCacheFlowTest.php`
