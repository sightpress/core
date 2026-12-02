# Dates, numbers and money in each language (I-9)

Dates, times, month and weekday names and numbers are written the way the reader's language writes them
("27 November 2026" in British English, "November 27, 2026" in American English, `1’234.5` in Swiss German), and
money always the way its own currency is written ("£12.50" on every page and in every language).

## For people using a site

- **Visitors** see a page's dates and numbers in the page's language, the same for everyone (on a site with one
  language: that language).
- **Admins, editors and members** see the admin panel, their account pages, emails and text messages with dates in
  their admin language, the same as its words. A language that isn't offered yet uses British English for both.
- **Date and time fields** keep the browser's own date picker; the hint next to them shows an example in your format
  ("for example 27/11/2026").
- The first day of the week, 12- or 24-hour clock, the order of day and month, and the decimal and thousands
  separators come with the language: nothing to set.

## For theme and module developers

- Twig: `value|format_date('long')`, `|format_time('short')`, `|format_datetime('medium', 'short')`,
  `|format_number(2)`, `|format_percent`, `|format_file_size`, `money|format_money`, `month_name(11, 'abbreviated')`,
  `weekday_name(1)` (ISO: 1 Monday … 7 Sunday), `first_day_of_week()`. Styles: `full`, `long`, `medium`, `short`;
  widths: `wide`, `abbreviated`, `narrow`. `user_date` / `user_datetime` still work.
- Modules: `SightPress\Module\Locale\LocaleFormats` from the site container (already in the right locale and time
  zone while something is rendered; `withLocale()` for an email's recipient), `SightPress\Module\Money\Money` +
  `MoneyFormatter`. Never build an `IntlDateFormatter` or `NumberFormatter` yourself.
- Money: integer minor units and an ISO 4217 code, always together (`new Money(1250, 'GBP')`). No site currency, no
  conversion. Each currency has one format, from the country that issues it (`EUR`: `12,50 €`); dollars other than
  `USD` keep their own sign (`CA$`).
- Machine dates (JSON-LD, sitemaps, CSV, exports, the CLI, logs, `<time datetime>`) stay ISO 8601.
- Calendars: Gregorian unless a locale names another with `-u-ca-` (for later languages).

## Code and tests

- `src/Template/FormatLocale.php` (the rule), `src/Template/Format/IntlLocaleFormats.php`, `CurrencyFormats.php`,
  `SiteLocaleFormats.php`, `src/Template/DateExample.php`, `TemplateExtension` (Twig). ADR-0091, ADR-0080.
- `tests/Unit/Template/Format/*` (golden tables per locale and currency, one place for formatters),
  `tests/Unit/Template/FormatLocaleTest.php`, `tests/Integration/Template/FormatLocaleFlowTest.php`.
