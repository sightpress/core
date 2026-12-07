# Asset delivery

What it does: the stylesheets, scripts, fonts and pictures every page needs are sent compressed, are kept by
browsers (and a CDN) until the next update, and never hold up the first paint. Nothing to switch on.

Who uses it: whoever runs the install (web server settings), theme authors and module authors. No permissions.

Operators:

- Addresses made by `asset()` carry a version (`/assets/css/site.css?v=…`). With the current version they are sent
  with `Cache-Control: public, max-age=31536000, immutable`; with another version or none, for five minutes. After an
  update the version changes, so browsers fetch the new files at once.
- Compression is the web server's job. The skeleton's nginx turns gzip on for text; Brotli needs the `ngx_brotli`
  module (not in the official nginx image): the skeleton's config has the lines to uncomment once it is loaded. Any
  other web server needs the same (Apache: `mod_deflate`, and `mod_brotli` for Brotli).
- Theme files published with `theme:publish-assets` (`/themes/<theme>/<version>/assets-<checksum>/…`) can be kept for
  a year: the skeleton's nginx does.
- No HTTP/2 push is needed or used.

Theme authors:

- Link files with `asset('css/site.css')`, never a fixed `/assets/…` address.
- Every `<script src>` needs `defer` or `type="module"`; `theme:validate` refuses a template with a script that blocks
  rendering.
- Preload only the font files the first screen uses, in the `head` block:
  `<link rel="preload" href="{{ asset('fonts/body.woff2') }}" as="font" type="font/woff2" crossorigin>`. The LCP image
  is preloaded by core (H-2.6).
- No build step is needed. Vite is optional (see the theme template's README); commit its output to `assets/`.

Module authors:

- Put static files in an `assets/` folder next to the package's `composer.json` and link them with
  `asset('modules/<module id>/css/x.css')`. They are served only on sites where the module is on, with the same
  headers, and the module's version is part of the address. Everything in the folder is public.

Accessibility: nothing changes for visitors; pages show sooner. Scripts that run after the page renders must not move
focus or content (unchanged rule).

Code: `src/Template/AssetUrls.php`, `src/Theme/Http/ThemeAssetHandler.php`, `src/Theme/ThemeAssets.php`,
`src/Theme/ThemeBlockingScripts.php`, `src/Module/ModuleAssetFolder.php`, `src/Template/ModuleAssets.php`; skeleton
`docker/nginx/default.conf.template`. Tests: `tests/Unit/Theme/ThemeAssetHandlerTest.php`,
`tests/Unit/Theme/ThemeBlockingScriptsTest.php`, `tests/Integration/Theme/ThemeAssetsTest.php`,
`tests/Integration/Module/ExternalModuleDiscoveryTest.php`, `tests/A11y/asset-delivery.spec.ts`.

Decision: ADR-0100.
