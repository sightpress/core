# 0093 — The table's shape, inline rich text and cut-off forms

- Status: Accepted
- Date: 2026-12-03

## Context

D56 adds a `table` block (BL-7, `page-editors.md` *First: the table block*), and the page editors of stage 6 read and
write tables from their first version. Three things it needs aren't in core: a stored shape everything agrees on, rich
text that stays inside one line (a table cell can't hold paragraphs, lists or pictures, but `RichTextSanitizer` has
one allow-list), and a page form that can't lose fields silently (a 12 × 100 table posts 1,200 cells, more than PHP's
default `max_input_vars` of 1,000; PHP keeps the first ones and drops the rest without a word, and `ServerLimitsCheck`
only warns).

## Decision

- **The stored shape** is `TableShape::schema()`: `caption` (plain text, up to 300 characters), `row_headings`
  (boolean), `columns` (1 to 12, each `{heading?, align?}`, heading up to 200 characters, `align` `center` or `end`;
  `start` is the default and isn't stored) and `rows` (1 to 100, each `{cells: [...]}`). A cell is `{html?}`, inline
  rich text up to 2,000 characters; an empty cell is `{}`, so the cells after it keep their place. The caption and
  headings aren't required by the schema: an unfinished or pasted table saves as a draft, and the table's
  accessibility checks (BL-7.2) keep it from being published. No merged cells, nested tables or footer rows.
- **One cell per column.** Core's JSON Schema subset compares no fields, so the count is checked by
  `TableShape::problems()`; a block type implements `ShapedBlockType` and `DefaultBlockValidator` asks it after the
  schema has passed. Everything that writes a table (the block on save, the block view, the page editors' codecs) goes
  through it. `TableShape::grid()` reads a stored table into exactly one place per column (a short row gets empty
  cells, a long one loses the extra ones), for the renderer, so no cell moves to another column.
- **`format: inline`** next to `contentMediaType: text/html` marks inline rich text. It is part of the block schema
  contract (`BlockSchema::FORMAT_INLINE`, documented in the block schema reference), so module blocks can use it;
  using it without `text/html` is a schema error. `RichTextSanitizer::sanitizeInline()` keeps the inline elements
  of the full list (`strong`, `em`, `b`, `i`, `s`, `sub`, `sup`, `mark`, `span`, `small`, `q`, `cite`, `abbr`,
  `code`, `kbd`, `a`, `br`, with `lang`, `dir` and colours). Paragraphs, lists, headings, quotes, `pre`, wrappers
  and table parts are taken away with their text kept; where one started or ended there is a line break (a space
  after a pasted cell), so words don't run together. Pictures, scripts and everything else go, as in the full list.
  Each cell is cleaned on its own, never a whole table. The block view shows inline rich text in a smaller text area.
- **Cut-off forms are refused.** The page form's last field is `form_end`. A post to the page editor without it, for
  saving or for any block button, changes nothing: the editor shows the page as it was stored, with the reason in the
  error summary (how many fields the server takes and the `max_input_vars` to ask for). Data that arrived is never
  saved in part.

## Consequences

- The table block (BL-7.2) and its block view (BL-7.3) only add rendering, checks and the grid control on top.
- A module's block type can store inline rich text with no code of its own; `ShapedBlockType` stays core-only until a
  module needs it (it would be a module-interface change).
- A site with a low `max_input_vars` can't save a long page at all instead of losing its end. The message says what
  to raise; `ServerLimitsCheck` keeps warning before it happens.
- `TableShape` and `TableEdit` are in `Block\Contract`, so the page editor (block view, history, later the document
  editors) shares them. `tools/translations.php` reads the schema there like a block type's, so its titles are
  translated.
