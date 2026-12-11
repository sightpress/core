# Area 4 — Content

- Reviewed: 2026-12-10, H-1.2, core `main` after 0.6.0 (8889268), against
  [ADR-0094](../../adr/0094-threat-model-and-security-review-map.md) area 4. Includes the stage-5 blocks and
  placeholders and the page editors (Markdown, HTML and text only) that come with 0.7.0.

## What was checked

- Rich text: `RichTextSanitizer` (`symfony/html-sanitizer`) keeps an allow-list of elements and attributes, allows links
  to `https`, `http`, `mailto`, `tel` and paths on the site only, and drops scripts, event handlers, iframes, forms and
  pictures; `StyleSanitizer` keeps only text and background colours written as hex.
- Saving: `PageEditor` runs `DefaultBlockValidator` and each block type's schema before anything is stored; a block's
  `render()` gets only validated data (`DefaultBlockRenderer`), and attributes are written with `Html`.
- Every `|raw` in core's templates: the public page's content, hero and aside and the editor's previews are built by
  `DefaultBlockRenderer` from validated blocks; `seo/head` from escaped values; dashboard widgets and charts from their
  own escaped HTML; the policy review from `PolicyText`, which core writes.
- The page editors (`PageDocumentHandler`, `DocumentAssembler`, `BlockDocument`, the Markdown, HTML and text codecs):
  View and Edit are checked on the page before anything is read or written; what a codec reads back is saved through
  `PageSaving` and the same block checks as the block view, never stored as it was typed; the preview validates the
  blocks before rendering them, and shows nothing when they are invalid; refs are looked up only among the opened page's
  blocks; locked blocks always take their saved data; the document's length, the number of blocks and their depth are
  limited; the stale-document check (`basis`) and the confirmation token stop a lost update; `HtmlCleaning` only reports
  what cleaning will remove.
- `MarkdownText` builds HTML from `league/commonmark`'s nodes and never uses its HTML renderer; nesting and delimiters
  are limited.
- `ImageAttributes::forTemplate()` (the new `image_attributes()` Twig function for themes) escapes every value and
  writes width and height only as integers.
- Placeholders (`Placeholders`, `RichTextPlaceholders`): filled after cleaning, and values are escaped; personal values
  only on members-only HTML (ADR-0089).
- Embeds (`EmbedBlock`, `EmbedProviders`): only the listed providers' hosts, which are also the only frame origins in
  the Content-Security-Policy; nothing loads until the visitor asks.
- Redirects (`PageRedirects`, `RedirectsHandler`, `PublicPageHandler`): targets are paths on the same site and in the
  same language; every `Location` is built on the site's own domain, so no redirect leaves the site.
- `PublicPageHandler`: drafts, pages in review, trashed pages and members-only pages answer 404 or "sign in" to someone
  who may not view them; revisions and previews are admin screens with View (area 3).
- Scheduled publishing: `PageSchedule` re-reads the scheduler's permissions when it runs (area 3).
- The Markdown versions (`PageMarkdown`, `HtmlToMarkdown`, `SeoFiles`): see below.

## What was found

- One finding in released code, handled privately; described here once its fixed release is out.
- One finding in the Markdown versions of pages, already handled privately by H-1.5 (input fuzzing and output escaping),
  which carries its tests.
- Hardening, fixed here: `MarkdownText` set `league/commonmark`'s renderer options to pass raw HTML and unsafe links.
  Its renderer is never used, so nothing could get through, but the options are now the safe ones (`html_input: escape`,
  `allow_unsafe_links: false`), so a later change can't turn them into a hole. The code is new in 0.7.0.

## Tests added

- None for the hardening: it changes no behaviour, and the page-editor tests (225 of them) pass unchanged.
- Escaping of every field and block on every output is fuzzed by H-1.5; the page cache by H-1.9.
