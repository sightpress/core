# Tables: foundations (BL-7.1)

The table block itself comes with BL-7.2 and its block view with BL-7.3; this is what they stand on (ADR-0093).

## What it does

- **A page that is too big for the server is never saved in part.** PHP takes only `max_input_vars` fields from a form
  (1,000 by default) and silently drops the rest. If that happens, the editor saves nothing, shows the page as it was
  last saved, and says what to ask the person who runs the server: raise `max_input_vars` to at least 5,000. The
  server-limits notice admins see and `bin/sightpress system:check` already warn about a low value before it happens.
- **Table cells hold one line of formatting.** Bold, italics, links, abbreviations, code, line breaks, other languages
  and text colours stay; paragraphs, lists and headings pasted into a cell become lines of text; pictures and scripts
  are removed.

## For developers

- `format: inline` with `contentMediaType: text/html` in a block schema: inline rich text, cleaned with
  `RichTextSanitizer::sanitizeInline()`. Documented in the docs repo's block reference.
- `TableShape::schema()` is the stored shape of a table (caption, `row_headings`, 1–12 `columns`, 1–100 `rows` of
  `cells`, an empty cell is `{}`); `TableShape::problems()` checks one cell per column and `TableShape::grid()` reads a
  table into one place per column. A core block type implementing `ShapedBlockType` gets its problems checked on save.
- The page editor form ends with `form_end`; a post without it is refused with 422.

## Docs to write

- Block reference: the table block (BL-7.2), with the stored shape above.
- Operator guide, PHP settings: why `max_input_vars` matters for long pages and tables.
