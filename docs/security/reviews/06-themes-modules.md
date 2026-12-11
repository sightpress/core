# Area 6 — Themes and modules

- Reviewed: 2026-12-10, H-1.2, core `main` after 0.6.0 (8889268), against
  [ADR-0094](../../adr/0094-threat-model-and-security-review-map.md) area 6. Includes the module and theme asset
  addresses (versioned, immutable) of 0.7.0.

## What was checked

- Module discovery (`ComposerModuleDiscovery`, `ModuleLoader`, `ModuleCatalogue`): only installed Composer packages that
  declare a module in `extra.sightpress.module` and require `sightpress/module-interface` are read; a module that fails
  to load is left out (`UnavailableModule`) and the site keeps working.
- Module routes (`RouteInstaller`, `ModuleGate`, `RoutePermissionMiddleware`): every route of an optional module is
  wrapped so it answers 404 when the module is off for the site; a route's `permission` is enforced by core; every
  module route is in the route-permission table (area 3), through the `acme/events` fixture.
- Module services (`ModuleScopedContainer`, `ModuleScopedRegistrar`, `ModulePolicy`): a module sees its own services and
  the contract's; `SiteModuleStore` keeps which modules are on per site, and `ModulePolicy` runs a module's migrations
  for the site it is turned on for.
- Themes (`ThemeLoader`, `ThemeRegistry`, `ThemeValidator`, `ThemeChecker`, `ThemeRemoteAssets`): a theme's files are
  checked before it can be chosen, and it may not load anything from another host.
- Theme, admin and module files (`ThemeAssetHandler`, `ThemeAssets`, `ModuleAssets`): a fixed list of types; every part
  of the path must start with a letter, digit, `_` or `-` (so `..` is refused), and the real path must be inside the
  theme's or module's `assets/` folder; only modules that are on for the site; `nosniff` on every file and a policy that
  runs nothing on SVG.
- `AssetUrls`: the version in an address is checked against the deployment's before a file is marked immutable.
- Switching modules (`SiteModuleCommand`, the Features screen with `module.manage`) and themes (`AppearanceHandler`,
  `PreviewTheme`): admin or operator only (area 3).

## What was found

- No finding. Modules and themes are code that the operator installs and trusts: module scoping guards against mistakes,
  not against a hostile module. Two hardening notes (the headers and file types of published theme files; saying in the
  module docs that modules are trusted code) are filed as issues for 0.7.0
  ([#187](https://github.com/sightpress/core/issues/187), [#188](https://github.com/sightpress/core/issues/188)).

## Tests added

- None: the route-permission table (area 3) covers module routes, and `ThemeAssets` already has path tests.
