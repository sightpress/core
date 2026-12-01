# 0090 — Language and region catalogues

- Status: Proposed
- Date: 2026-12-01

## Context

Interface text came in one full XLIFF file per locale (ADR-0026): another kind of Portuguese or Spanish meant copying
more than 2,000 texts and keeping the copies in step. 0.6 adds regions of English, Portuguese and Spanish and starts
French, German and Italian.

## Decision

- **Language files and region files.** Each domain has one `<domain>.<lang>.xlf` with every text, in the wording of the
  language's main country (`en` British, `pt` European Portuguese, `es` Spain, `fr` France, `de` Germany, `it` Italy),
  and one `<domain>.<lang>-<REGION>.xlf` per region people can choose, with only the texts that differ there. A region
  file may be empty: that it is there makes the region selectable. People never choose a language without a region.
- **Lookup**: the region, its parent region, the language, the tenant's admin language the same way, the en-GB text
  (the message id). Files are read when a text is first looked for in them, so a region costs nothing it doesn't use.
- **Parent regions** are an explicit list in `LocaleFallback`, with only `es-419` (Latin America) for now: `es-CO` gets
  Latin American wording without a file of its own. CLDR's other parents (`en-001`, `pt-PT` for African Portuguese)
  add nothing, because `en` is British English and `pt` is European Portuguese. A site's own languages use the same
  rules. `LocaleCode` accepts `419`, so `/es-419/` is an address; other area codes stay refused.
- **Old layout.** A package with full region files and no language file (a module made for 0.5) works as before:
  `pt-BR` uses its `pt-PT`. A module needs `<domain>.en.xlf` or `<domain>.en-GB.xlf`.
- **Drafts.** XLIFF's `state` says how far a text is: `initial` (not translated), `translated` (drafted), `final`
  (reviewed by a fluent speaker). `resources/translations/offered.php` lists the regions people can choose; the files
  of other languages and regions ship but are not read. `admin.draft_languages` in `config/tenant.php` offers them to
  reviewers. A list, not a count of the states on every request, because that would mean reading every file.
- **`translations:check [path] [--report] [--final]`**, also `vendor/bin/sightpress-translations` for packages: language
  files are complete, region files only have texts that differ from what the region would get without them, values,
  exact plural branches, choices and tags match the source, `trgLang` matches the name. `--report` says how much is
  `final`; `--final` fails when something offered isn't, before a release. `tools/translations.php` keeps finding the
  texts in code; its `update` no longer rewrites what it doesn't change.
- **Spanish.** People who had chosen `es` move to `es-ES`, with the same texts. Sites written in `es` keep their
  addresses.

## Consequences

- A new text needs a draft in every language file, and a region override only where the wording differs.
- A new text in an offered language is a draft until someone reviews it, and is shown meanwhile, as before; `--final`
  keeps it from being forgotten in a release.
- A translation with a straight apostrophe in front of a brace (`l'{name}`) is refused, because ICU would read it as a
  quotation and show the braces.
