# 0109 — Versioning and backward compatibility

- Status: Proposed
- Date: 2026-12-16

## Context

Semantic Versioning lets a `0.x` release change anything. SightPress is at `0.7`, but people already run it, keep
their settings in `config/tenant.php` and `.env`, script `bin/sightpress`, bookmark its addresses, and write modules
and themes outside core. Until now nobody has written down what a version number promises, so every release decided
on its own whether a change needed a note in `UPGRADE.md` and the *Update SightPress* guide.

`bin/sightpress upgrade` (H-4.1) and the upgrade CI (H-4.3) need a fixed answer: which changes an upgrade must carry
people through, and which ones a patch may never contain. The API freeze for `1.0.0` (H-7) needs the list of public
surfaces before it can mark the rest `@internal` and switch on a BC-check.

What exists today:

- `core`, `skeleton` and `docs` release together, with the same minor; patches of each come out on their own.
  `module-interface` and `theme-interface` have their own versions (`0.7.x` and `0.4.x` now), and core requires a
  caret range of each, so a new minor of an interface reaches core only when core asks for it.
- release-please bumps the minor before `1.0.0` for a `feat` and for a breaking change (`bump-minor-pre-major`), and
  the patch only for fixes. A breaking change can't be released as a patch from `main` by mistake.
- Security fixes go into the latest release of each package only (the *Supported versions* page in the docs).
- Some formats already upgrade themselves: `config/sites.php` has a format version and `site:registry:upgrade`
  (ADR-0002), stored blocks have a version per type and `BlockUpgrader`, and moved pages keep a redirect (ADR-0027).

## Decision

### What a version number promises

- **Before `1.0.0`** (`0.MINOR.PATCH`):
  - A **patch** never breaks a public surface. It fixes bugs and security problems, may add a missing translation,
    a check or a warning, and needs nothing from you besides `composer update` and, when the notes say so,
    `site:migrate --all`.
  - A **minor** may add anything. It may break a public surface only with an upgrade note and, where it can, a
    deprecation path: the old name, key, option or address keeps working for that minor and warns.
  - The only exception to "a patch never breaks" is a security fix that can't be made any other way. The release
    notes and the advisory then say exactly what stopped working and what to do instead.
- **From `1.0.0`**: strict Semantic Versioning. A patch fixes, a minor adds and deprecates, only a major removes or
  changes a public surface. Anything removed in a major was deprecated, with a warning, for at least one minor
  before it. A BC-check runs in CI (H-7).
- **`module-interface` and `theme-interface`** follow the same rules with their own numbers. They reach `1.0.0` first
  (H-7), and core, modules and themes then require `^1.0`.

### The public surfaces

These are public. Each one is defined in one place, which a later check (H-5.1, H-7) can read:

| Surface | Defined in |
| --- | --- |
| The module contract: every type outside `SightPress\Module\Internal` | the `sightpress/module-interface` package (`src/`) |
| The theme contract: every type outside `SightPress\Theme\Internal`, the theme manifest schema, the required templates, the template variables and functions, and the token names | the `sightpress/theme-interface` package (`src/`, `resources/theme.schema.json`, `src/Template/RequiredTemplates.php`, `src/Template/TemplateApi.php`, `src/Token/`) |
| Command names, arguments, options, exit codes (0 on success) and the `--format=csv\|json` outputs | core's commands in `src/*/Command/`, each implementing `SightPress\Module\Console\Command` and registered by its module; `bin/sightpress-theme` and `bin/sightpress-translations` |
| `config/tenant.php` keys, their values and defaults | `src/Tenant/TenantConfig.php` (`TenantConfig::fromArray()` validates them), read by `src/Tenant/TenantConfigLoader.php` |
| The custom session store a tenant may name in `session.store` | `src/Http/Session/SessionStore.php` |
| Environment variables (`.env`) | read in `src/Tenant/TenantConfig.php`, `src/Tenant/TenantCache.php` and `src/Kernel.php`; the limit variables in skeleton `docker/php/limits.sh`; all listed in skeleton `.env.example` |
| `config/sites.php` (the site registry): kept readable, upgraded by `site:registry:upgrade` | `src/Tenant/SiteRegistryFormat.php`, `src/Tenant/SiteRegistryUpgrader.php` |
| The project layout: `bin/sightpress`, `config/`, `sites/`, `var/` and their defaults | `src/Kernel.php` (`Kernel::boot()`) and `src/Tenant/TenantConfig.php` |
| Addresses people bookmark or machines fetch: public pages and their language prefixes (ADR-0007), `/search`, `/login`, `/logout`, sign-up and password reset, `/account/…`, `/admin` and the admin screens, `/sitemap.xml`, `/robots.txt`, `/llms.txt`, `/llms-full.txt` | the `routes()` of each core module, `src/*/*Module.php` (for example `src/Page/PageModule.php`, `src/Auth/AuthModule.php`, `src/Seo/SeoModule.php`, `src/Search/SearchModule.php`) |
| The page notations: Markdown, HTML and text only (ADR-0095) | `src/Page/Admin/Document/Markdown/MarkdownCodec.php`, `src/Page/Admin/Document/Html/HtmlCodec.php`, `src/Page/Admin/Document/Text/TextCodec.php` |
| Block types and their fields (what the notations and themes see) | `src/Block/Type/`, stored data upgraded by `src/Block/BlockUpgrader.php` |
| Permission names (`site:role:grant` and custom roles use them) | `src/Rbac/CorePermissions.php` and the `permissions()` of each core module |
| The *Download your data* ZIP: `data.json` and `data.html` | `src/Privacy/Export/ExportBuilder.php`, written by `src/Infrastructure/Privacy/ZipWriter.php` |
| Translation files of modules and themes: `<domain>.<locale>.xlf` in XLIFF | `src/Module/Registrar/TranslationCollector.php`, checked by `src/Template/Command/CheckTranslationsCommand.php` |
| The supported PHP versions, PHP extensions and database engines | core `composer.json` (`require`) and the DB matrix |

Not public, and free to change in any minor: classes in core's `src/` (including `src/*/Contract/`, which outside
code can't reach because modules depend on `module-interface` only), database tables and columns (migrations own
them), the search index format (rebuilt by `upgrade`), cache and log formats, the wording of messages and of the
interface, and the HTML and CSS of the admin screens. A change to `src/*/Contract/` still needs an ADR (README).

### Deprecation

- **PHP types and methods** in the interfaces: `@deprecated` with the replacement and the version it goes away in,
  plus an `E_USER_DEPRECATED` when it is used.
- **Commands and options**: the old name keeps working and prints one line saying what to use instead.
- **`config/tenant.php` keys and `.env` variables**: the old one keeps working and `system:check` warns about it.
- **Addresses**: the old one answers with a permanent redirect (`301`) to the new one.
- **Notations and the export ZIP**: readers accept the old form; fields are added, not renamed, inside a minor.
- **Stored data and the registry**: no deprecation needed; `site:migrate`, `BlockUpgrader` and
  `site:registry:upgrade` move them on, and `upgrade` (H-4.1) runs all three.

Before `1.0.0` the warning lasts at least until the next minor, where it can. From `1.0.0` it lasts at least one
minor, and the thing it warns about goes in the next major at the earliest.

### Upgrade notes

- A commit that breaks a public surface says so with `!` and a `BREAKING CHANGE:` footer, so release-please puts it
  in the release notes and bumps the minor.
- The same PR adds the note to core `UPGRADE.md` and to the per-version section of *Update SightPress*
  (`docs/how-to/update-sightpress.md`), under *New in 0.N* with *For module authors* and *For theme authors* where
  they apply. The release notes link to it.
- A note says what changed, who it affects (people who run SightPress, site admins, module authors, theme
  authors), what to do, which command to run, and until which version the old way keeps working. Plain English,
  no class names in the parts for people who run sites.

### Supported versions

The *Supported versions* page in the docs (`docs/security/supported-versions.md`) stays the one place that says which
versions get fixes. Before `1.0.0` that is the latest release of each package only. The support period after
`1.0.0` is decided with `1.0.0`.

### What comes later

This decision only names the surfaces. Marking the rest of core `@internal`, the BC-check
(`roave/backward-compatibility-check`) in CI and tagging the interfaces `1.0.0` are H-7. Generated reference pages
that fail when a command, key or permission and its page drift apart are H-5.1. The files people copy from the
skeleton to deploy are left to the deployment ADR (ADR-0110, H-3.0).

## Consequences

- People who run SightPress can update to any patch without reading anything, and know a minor tells them what to
  do. `bin/sightpress upgrade` (H-4.1) can treat every change to stored data as its job and everything else as a
  note.
- Every PR that touches a surface in the table needs either no break, or a note in two places and a deprecation path.
  Reviewers check that; until H-7 nothing checks it automatically.
- Renaming a command, a key or an address now costs a release of both names. That's the point, but it slows clean-ups:
  batch them into one minor.
- Patches can't carry new required settings or renamed options, so a fix that needs one waits for the minor, unless
  it is a security fix.
- The table is the input for H-5.1's drift checks and H-7's `@internal` sweep. A new public surface (a new kind of
  file people keep, a new export) is added here by a new ADR that supersedes this one.
