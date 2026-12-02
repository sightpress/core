# 0092 — Sites with one language show nothing about languages

- Status: Proposed
- Date: 2026-12-02

## Context

D55: a site written in one language shows nothing about languages. Most screens already hid their language controls,
each with its own `count($site->locales)` check; some didn't (menu entry texts, captions, the Privacy Policy review,
the redirect hints, machine-drafted labels of a language that was removed). Removing languages down to one keeps the
translations, and the addresses of a removed language were "not found" although they may be linked and indexed
(gap 17).

## Decision

- **One check**, `Site::isMultilingual()`, used by every core screen; modules get the same answer from
  module-interface's `SiteLanguages::isMultilingual()` (`SiteLanguageList`, in the site container). Themes get a `site`
  global with `site.multilingual`, read when a template asks.
- **Hidden with one language:** the public switcher, `hreflang` and `x-default` (HTML and `Link`), sitemap
  `xhtml:link` and the per-language sitemaps, `og:locale:alternate`, `Accept-Language` negotiation and
  `Vary: Accept-Language`, `llms.txt` language sections, the editor's *Translations* panel and translate actions, the
  revisions', redirects' and analytics' language columns and reports, "in {language}" labels (menu entries, alt text,
  transcripts, captions, the Privacy Policy review) and language examples in hints. The audit log keeps its entries:
  it records what happened.
- **Translations are kept.** Removing a language never deletes what was written in it; adding it back shows it again.
  Its editor routes stay 404. The confirmation says how many pages are translated and, when one language is left, that
  the site then shows nothing about languages.
- **Addresses of a removed language** (gap 17): while the page's translation in it is stored, a 301 to the same page
  in the closest of the site's languages (the default one at the latest), Markdown addresses included; 404 otherwise.
- **The admin language list** (in the admin header and *My account*) is shown only while more than one admin language
  is offered, whatever the site's languages.
- **Themes:** `languages` is always empty on a one-language site; `ThemeLanguageSwitcher` renders the shell and each
  layout as such a site does, and the theme check fails a theme that still links to other languages (`hreflang`).

## Consequences

- A new screen with anything about languages uses `isMultilingual()`; the integration sweep
  (`SingleLanguageSiteTest`) lists the screens and the markers to keep it so.
- A 301 from a removed language can be cached by browsers; adding the language back makes its addresses answer again,
  but a browser may follow the cached redirect until it expires.
