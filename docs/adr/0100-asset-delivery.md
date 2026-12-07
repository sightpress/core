# 0100 — Asset delivery

- Status: Proposed
- Date: 2026-12-07

## Context

`0.7.0` makes SightPress fast without anyone tuning it (H-2, ADR-0096). Pages are cached and purged; the files every
page needs (stylesheets, scripts, fonts) should cost nothing after the first visit, should never hold up the first
paint longer than they must, and should arrive compressed, with no build step for theme authors and no HTTP/2 server
push (browsers dropped it).

Theme files were already versioned (`asset()` adds `?v=`, made from core's version, the theme and its colours) and
kept for a year. But any `?v=` got a year, even one this deployment never wrote, so during a rolling update a server
still on the old version could answer the new address with the old file for good. The code and embed blocks loaded
their scripts from fixed addresses without a version, so browsers asked for them again every five minutes. External
modules had no way to ship static files at all. The skeleton's nginx sent everything uncompressed and gave the
published theme files no cache header.

## Decision

### Versioned and immutable

- Every file core links to goes through `asset()` (`AssetUrls`): theme files, the admin panel's files under `admin/`,
  core's own scripts (the code and embed blocks' scripts too, rendered with the site's templates) and module files.
  The version names core, the site's theme and colours, and the modules that ship files.
- `/assets/…` answers with `Cache-Control: public, max-age=31536000, immutable` only when `?v=` is the version this
  deployment writes (`AssetUrls::isCurrentVersion()`); another version, or none, gets `public, max-age=300`. A server
  that is behind during a rolling update therefore never pins its old file under the new address.
- **Module files:** an external module's package may have an `assets/` folder next to its `composer.json`. Core serves
  it under `/assets/modules/<module id>/…` (`asset('modules/acme.events/css/events.css')` in the module's templates),
  only on sites where the module is on, through the same handler and with the same headers as theme files. The
  package's installed version joins the asset version, so updating the module changes the addresses. No contract
  change was needed: the folder is found from the module class's package. Core's own modules keep their files in
  core's `resources/assets`.
- Theme files published for a CDN (`public/themes/<id>/<version>/assets-<checksum>/`) have the checksum in the path;
  the skeleton's nginx sends them with the same year-long `immutable` header.

### Nothing blocks rendering but the theme's stylesheets

- Every `<script src>` is `defer` or `type="module"` (or `async`); inline scripts are only data (JSON-LD). The theme
  check refuses a template with a script that would block rendering (`ThemeBlockingScripts`, run by `theme:validate`
  and before a theme is applied), and a unit test runs the same check over core's views and the default theme.
- `preload` is used only for what a page really uses first: fonts a theme ships (`<link rel="preload" as="font"
  type="font/woff2" crossorigin>` in the theme's `head` block, for the one or two files the first screen needs) and
  the LCP image (H-2.6). Core preloads nothing else; no `modulepreload` chains, no `preconnect` (nothing comes from
  another server).

### Compression (gap 11)

- The skeleton's nginx turns gzip on for every text type, PHP's pages included, with `Vary: Accept-Encoding`. The
  official nginx image has no Brotli module, so the config has a commented Brotli block that names the module
  (`ngx_brotli`) and how to load it; the operator guides say how to add it. Browsers that read Brotli get gzip
  meanwhile, which is what Lighthouse asks for.
- Files nginx sends from `public/` with a `?v=` get a year, others five minutes.

### No build step

Themes are plain CSS, JavaScript and Twig. The theme template documents Vite as an option for authors who want one;
its output is committed to `assets/`, so installing a theme never runs a build, and core never needs Node.js to serve
a site.

### Checked

`tests/A11y/asset-delivery.spec.ts` runs on the demo site that the accessibility workflow makes in the skeleton and
serves through its nginx (`http://127.0.0.1:8080`): every script is deferred or a module, every stylesheet and script
is versioned and kept for a year, every text response over 1,400 bytes is compressed, and Lighthouse finds no script
among the render-blocking requests, the page compressed and at most 300 ms to save on the first paint.

Lighthouse 13 replaced the "render-blocking resources" and "text compression" audits with insights. The
render-blocking insight lists every stylesheet in `<head>`, however small, so it only passes with all CSS inlined into
every page, which would undo the year-long caching of the stylesheets. The check therefore allows the theme's own
two versioned stylesheets (`tokens.css`, `css/site.css`) with a budget on the estimated saving, and fails on any
script. The document latency insight checks the page itself; the old audit's check of every text file is done from
the responses' `Content-Encoding`. The default theme has no build step, so its scores are what a theme without one
gets; the performance budgets themselves are H-2.7's.

## Consequences

- A repeat visit fetches no stylesheet, script or font at all until the next update, and an update reaches every
  browser at once because the addresses change.
- A module author who wants a stylesheet or a script puts it in the package's `assets/` folder; nothing to register.
  The folder is public: it must hold only files meant for browsers.
- A theme that adds a blocking script is refused by `theme:validate`, so the rule holds for third-party themes too.
- An nginx in front of SightPress that isn't the skeleton's needs the same gzip lines; the operator guides carry
  them, with the Brotli option.
