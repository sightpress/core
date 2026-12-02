# Sites with one language (I-10)

A site written in one language shows nothing about languages: no list of languages on its pages, no translation
screens in the admin panel, no "in British English" next to fields. Add a second language and all of it comes back.

## For people using a site

- **Site admins** add and remove languages in *Settings → Languages*. Removing a language keeps every translation
  written in it, hidden; the confirmation says how many pages are translated, and that with one language left the
  site shows nothing about languages. Adding the language again brings the translations back as they were.
- **Visitors** following an old link to a removed language (`/pt-pt/sobre`) are sent to the same page in the site's
  language while the translation is kept; otherwise they get "not found".
- **Editors** see no *Translations* panel, no *Translate* or *Draft a translation* buttons, and no language columns in
  revisions, redirects or analytics on a one-language site. Menu entries have one *Text* field, media one alt text,
  one transcript and one captions file.
- The admin panel's own language list appears only while more than one admin language is offered.

## For theme and module developers

- Themes: `languages` is empty on a one-language site and `site.multilingual` is false. Show the language switcher only
  when `languages` is not empty. `theme:validate` (and applying a theme) fails a theme whose pages still link to other
  languages (`hreflang`) on such a site.
- Modules: `SightPress\Module\Site\SiteLanguages` from the site container: `isMultilingual()`, `locales()`,
  `default()`. Hide language switchers, columns, filters and translate actions when `isMultilingual()` is false.

## Code and tests

- `Site::isMultilingual()`, `Site\Contract\SiteLanguageList`, `Template\ThemeSite`, `Theme\ThemeLanguageSwitcher`,
  `PublicPageHandler::removedLanguage()`, `PageOverview::translatedInto()`. ADR-0092.
- `tests/Integration/Site/SingleLanguageSiteTest.php` (the sweep), `SiteLanguagesFlowTest`,
  `tests/Unit/Theme/ThemeLanguageSwitcherTest.php`.
