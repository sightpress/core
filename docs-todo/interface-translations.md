# Interface languages (I-3, I-5)

The words SightPress itself shows — the admin panel, sign-in pages, forms, error pages, emails — are translated. It
ships in British English (the source), European Portuguese and Spanish.

## For people using a site

- **Admins and editors** choose the admin panel's language with the **Language** list at the top of every admin
  screen, or in *My account*. Each language is written in its own words ("Español de España", "Português europeu").
- **Visitors** see a page's menus, buttons and messages in the page's language, and a **Languages** list at the top of
  pages that are translated, to read the same page in another language.
- **Emails** (codes, invitations, review requests, contact messages) are in the recipient's language, otherwise the
  site's main language. They still never contain a link.
- Languages without a translation of their own use the closest one (Brazilian Portuguese uses European Portuguese),
  otherwise British English.

## For developers

- Write sentences with values as `new Message('Saved “{title}”.', ['title' => $title])`, never `sprintf()`; plurals as
  `{count, plural, one {# page} other {# pages}}`. Templates: `{{ t('Text') }}` or `{{ t(message) }}`.
- Catalogues (XLIFF 2.0, the en-GB text is the key): a **language file** `messages.<lang>.xlf` with every text, and a
  **region file** `messages.<lang>-<REGION>.xlf` per region people can choose, with only the texts that differ there
  (`messages.pt.xlf`, `messages.pt-BR.xlf`). A region file may be empty. `messages.en.xlf` is the source.
- A text is looked up in the region, its parent region (`es-419` for Latin America), the language, then en-GB.
- `composer translations` (part of `composer check`) fails on missing, unused or untranslated texts, on text built at
  run time, and on anything `translations:check` finds. `php tools/translations.php update` adds new texts and takes
  unused ones out; it leaves the rest of the files as they are.
- `bin/sightpress translations:check [path] [--report] [--final]`, or `vendor/bin/sightpress-translations
  translations:check` in a module or theme: language files are complete, region files hold only differences, values,
  plurals and tags match, `trgLang` matches the name. `--report` gives the reviewed share of each file.
- Write ’ rather than ' in translations: `l'{name}` would be read as a quotation.
- Drafted regions (I-6): `en-US`, `en-CA`, `en-AU`, `en-NZ`, `en-IE`, `pt-BR`, `es-419`, `es-MX`, `es-AR`, `es-US`. Drafted languages (I-7):
  French (`fr-FR`, `fr-BE`, `fr-CH`, `fr-CA`), German (`de-DE`, `de-AT`, `de-CH`), Italian (`it-IT`, `it-CH`), with starter
  pages and a glossary each (`resources/translations/glossary/`). Starter pages of a language follow `offered.php` too.
- Language selects group the regions under their language once a language has more than one; every option has its
  `lang`, so a screen reader reads it in its own voice.
- `resources/translations/offered.php` lists the regions people can choose. The others ship as drafts; set
  `admin.draft_languages` to `true` in `config/tenant.php` to see them while reviewing.
- A module made for 0.5 (`acme.en-GB.xlf`, `acme.pt-PT.xlf`, no language file) works as before.
- ADR-0026, ADR-0090. Tests: `tests/Integration/Template/RegionsKeepTheirTextTest.php`, `tests/Integration/Template/TranslationLintTest.php`, `tests/Integration/Template/AdminInSpanishTest.php`,
  `tests/Unit/Auth/PasswordResetTest.php` (emails in every shipped language, no links), `tests/A11y/languages.spec.ts`,
  `tests/A11y/translations.spec.ts`.

## Review

A fluent speaker of European Portuguese and of Spanish reviewed the `pt-PT` and `es` catalogues on 2026-11-18,
and the texts added after that (sign-up, upload limits, analytics, AI assistant) on 2026-11-19. Reviewed texts
carry `state="final"`, drafts `state="translated"`, and texts still to translate `state="initial"`.
