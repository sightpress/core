# 0089 — Placeholders in text

- Status: Accepted
- Date: 2026-12-01

## Context

BL-6 lets editors write a detail of the site once (`{{ site.phone | "call us" }}`) and have it kept up to date
everywhere. ADR-0078 is the contract for modules. A value can come from anyone who can change a setting or an account's
name, and some values are about the person reading.

## Decision

- **Stored as written, filled in when drawn.** `DefaultBlockRenderer` fills a block's data in just before its type
  draws it, so each value goes through that type's own escaping for HTML and Markdown. Rich text is filled in as a
  document: values become text nodes. In links, values are percent-encoded (digits only after `tel:`), a value at the
  start may be a whole address if it is a safe one, and the result is checked like any link; otherwise it is `#`.
- **Where.** Texts and links of heading, hero, text, quote, list, callout, accordion, questions and answers, call to
  action and buttons, and the search title and description. Never in code, also not in `<code>`, `<pre>` and `<kbd>`.
- **Saving** refuses a name nothing has. Links are checked with an example in place of the placeholder. Rich text is
  cleaned with placeholders behind random words, which are then put back escaped.
- **Personal values** (`user.*`, and modules' personal placeholders) need `PlaceholderPage::$viewerId`, which only
  `PublicPageHandler` gives, only for HTML, only for a members-only page and someone signed in. Markdown, `llms.txt`,
  structured data, search documents, previews and publish checks never have it, so they show the fallback. A
  members-only page that holds one is `private, no-store` without an `ETag`. Modules listening to
  `PublicPageRendering` get the content without personal values, because the description made from it goes into
  `<head>` and the JSON-LD.
- **Modules** can't take `site.*`, `page.*` or `user.*`. A resolver that fails gives no value; the module's name and the
  kind of error are logged, never the value. Only personal placeholders get the reader's account id.
- **Publish checks** warn about what will show nothing.
- **Insert detail** is a menu button after each field. The page also has the list of details, so nothing needs
  JavaScript.

## Consequences

- `{{ name }}` in those texts can't be literal any more; the code block is for that. Text in double braces that doesn't
  start like a name is left alone.
- A change of the site's profile marks the search index out of date (ADR-0087). `{{ year }}` in the index is as of its
  last update.
- `BlockContexts::create()` takes the page. The module `block` needs `user`.
