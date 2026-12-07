# 0097 — `module-interface` 0.7: the cache contract

- Status: Proposed
- Date: 2026-12-07

## Context

The page cache (H-2.1) and the read cache (H-2.3) of ADR-0096 must work for modules too, and modules depend on
`module-interface`, never on core. A module that renders a public page must be able to say what the page shows so a
change drops it, a module whose content changes must be able to purge, and a module that reads the same settings on
every request needs the same read cache core uses. Nothing a module renders today expects to be cached, so turning
the cache on must not change what an existing module's visitors see.

## Decision

`module-interface` `0.7.0` adds, all in `SightPress\Module\Cache` unless named:

- **`Routing\Route::$cacheable`**, last constructor argument, default `false`. Only a public `GET` route can be
  cacheable (no `permission`, not under `/admin`); the constructor refuses anything else. Existing module routes are
  never cached. Core's own public routes use the same flag.
- **`CacheTags`**: the tags of one response, kept by core on the request (`CacheTags::of($request)->add(…)`; outside
  a request core answers, an empty set nobody reads). A tag is `kind:id`, at most 120 characters; core's kinds are
  `page`, `menu`, `media`, `settings`, `profile`, `theme` and `module`, and a module may add its own
  (`acme_event:42`). Core adds `module:<id>` to every response of a module route, so a module turned off, or its
  tag purged, drops everything it rendered.
- **`PageCachePurger`** (site container, core-implemented): `purgeTags(string ...$tags)` and `purgeSite()`. Purges
  are synchronous and reach every app server that shares the store (ADR-0096).
- **`ReadCache`** (site container, core-implemented): `get($module, $key, $compute, $tags, $ttl)`, `delete()` and
  `clear()`. Entries are per site and per module and always carry `module:<id>`; any other tag given drops the
  entry when purged. The module id is an argument rather than inferred, because one site container serves every
  module and services don't know who asks.
- **`Event\PageCachePurged`**: the tags purged or the whole site, and the admin who cleared it (null for automatic
  purges and the command line), so a module that copies pages elsewhere (a CDN, an external search provider) can
  follow.

Core implements the contracts with the store of ADR-0096, requires `^0.7` in the same PR that uses them, and runs
the fixture module (`tests/Fixtures/modules/acme-events`) with one route opted in.

## Consequences

- A minor release: one optional constructor argument and new types; `ContractShapeTest` pins them.
- A module author who forgets to tag a cacheable page still gets correct pages after any whole-site purge and at the
  end of `cache.ttl`; the module tag makes "turn it off and on" a fix for everything the module shows.
- `ReadCache` takes values that serialise; personal data must never go in it (documented on the interface).
