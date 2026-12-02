# 0091 — The format locale and money formats

- Status: Proposed
- Date: 2026-12-02

## Context

D54: dates, times, calendar names and numbers follow the locale the person chose, the default locale where there is
no choice; money follows its own currency. Before 0.6, `DateFormatter`, the chart formats, file sizes, starter pages
and the generated Privacy Policy each built their own `intl` formatter, from the viewer's locale as it was stored,
even where the admin was not offered in it. ADR-0080 gives modules `LocaleFormats` and `MoneyFormatter`; this ADR
is core's side of it.

## Decision

- **One rule, `FormatLocale`.** A public page (and its search, Markdown, the contact form's email) is formatted in the
  page's locale, the same for every visitor, so cached pages never vary by reader; on a site with one language that is
  its default. Everything for a person (admin, account pages, their emails and texts) is formatted in the region of
  the admin language they are shown (`Translations::catalogueLocale()`), so dates match the words around them: a
  person who chose `de-CH` before it is offered gets en-GB. `Viewer::forPage()` marks a page viewer. Machine dates
  (CLI, logs, CSV, JSON-LD, sitemaps, `<time datetime>`, exports) stay ISO 8601.
- **One implementation, `IntlLocaleFormats`**, with every `IntlDateFormatter` / `NumberFormatter` cached per locale,
  time zone and pattern for the process. No other class in `src/` builds one (a unit test checks).
  `SiteLocaleFormats` is the site container's `LocaleFormats`: the format locale of whatever is being rendered, the
  site's default outside a render.
- **Calendars.** Gregorian, unless the locale names another with `-u-ca-` (gap 15). Site locales can't carry the
  keyword yet; that waits for a language that needs it. Scheduling, retention and analytics maths stay Gregorian UTC.
  Month and weekday names use ICU's stand-alone and in-sentence patterns (`LLLL` / `MMMM`, `cccc` / `EEEE`).
- **Money** (gap 16): `CurrencyFormats` formats a `Money` in the locale of the country that issues its currency (a
  table in the class; `EUR` as `12,50 €`), with the currency's own decimals, the same on every page and in every
  admin language. Dollars, pesos and yuan other than `USD` and `JPY` keep their international symbol (`CA$`, `MX$`,
  `CN¥`), because the same page may show two of them. A currency missing from the table is written with its code.
  There is no site currency and no conversion.
- **Twig** (`format_date`, `format_time`, `format_datetime`, `format_number`, `format_percent`, `format_file_size`,
  `format_money`, `month_name`, `weekday_name`, `first_day_of_week`, `date_example`) for core and themes;
  `user_date` / `user_datetime` stay.
- **Date fields** keep the browser's own pickers and ISO values; their hints show an example in the reader's format
  (`DateExample`, a `Message` value: "27/11/2026", "11/27/2026").

## Consequences

- The admin formats dates like its text, so changing the offered regions changes both together.
- The contact form's email is now in the language of the page it was sent from, no longer always the site's default.
- An ICU update can change a format (a space, a comma); the golden tests say so, and that is the intended behaviour.
- A currency's format is a choice in a table, not CLDR's per-locale data; a module that needs another one says why
  first.
