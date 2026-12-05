# 0086 — Quote, list, callout, accordion, FAQ, divider and space blocks

- Status: Accepted
- Date: 2026-11-30

## Context

BL-3 adds the cheap block types the preview page of `theme-interface` 0.4 has samples of. Each is something people
could write in a text block, but not without HTML, and not always in an accessible way.

## Decision

- **`quote`**: `<figure><blockquote>` with a `<figcaption>`. The source's address is checked like any link and is the
  `cite` only when it is a web address. Looks: plain, large, card.
- **`list`**: a real `<ul>` or `<ol>` (with a start number). A checklist's items say "Done:" or "To do:" in words that
  screen readers read; the boxes are drawn in CSS. Empty items are refused.
- **`callout`**: the kind (info, tip, warning, success) is data, not a look, because it is meaning: it is printed as a
  word and an icon, and in Markdown. `role="note"`, never `alert`. The accent colour is only a border; text stays on
  the surface or accent pair core checks for every theme.
- **`accordion`** and **`faq`** are two types, because only questions and answers may be given to search engines. Both
  are `<details>`, work without JavaScript, and print everything in Markdown. A page has one `FAQPage` node at most:
  the questions of several blocks (also in columns) are merged into it.
- **`divider`** is an `<hr>`; **`spacer`** is `aria-hidden` and has no Markdown.
- **Words in the page's language.** Blocks that print words of their own take `Translations` and use the language of
  the page, so HTML and Markdown agree.
- **`enumLabels`** is a new note in block schemas: what the editor calls each value of an `enum`. The catalogue check
  finds them, so they are translated. Without them values are still made readable, as before.

## Consequences

- `RichTextLinksRule` checks rich text in lists of items too, and `BlockRichText` gives any block's rich text as
  Markdown or plain text.
- Modules can use `enumLabels`; an older core refuses it as an unknown keyword.
