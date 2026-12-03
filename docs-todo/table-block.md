# The table block (BL-7.2)

A data table: a caption, a row of column headings, an optional heading column, and rows of cells (ADR-0093). Its
block view, with a grid and buttons for rows and columns, comes with BL-7.3.

## What it does

- **A real table at every width.** A wide table scrolls inside its own area, which the keyboard can reach (Tab, then
  the arrow keys) and which screen readers name by the caption. The page itself never scrolls sideways.
- **Caption and headings.** The caption is the table's name and is always shown. Every column has a heading; with
  *row headings* on, the first cell of each row is that row's heading.
- **Looks:** *Plain* (default), *Striped* or *Compact*, plus the usual width and spacing. Each column can line up its
  text at the start (default), in the centre or at the end; this follows the page's writing direction.
- **Cells** hold one line of formatting: bold, italics, links, abbreviations, code, line breaks, other languages.
- **Accessibility checks.** A table without a caption, a column without a heading, a row without its heading (when
  row headings are on) or a link without text can be saved as a draft but not published. Vague link text, two columns
  with the same heading and a table of one column are warnings.
- **Text versions:** the `.md` page has the caption as a paragraph, then a pipe table (`|` in a cell is escaped).
  Site search finds the caption, the headings and the cells.

## For developers

- `TableBlock` (`table`, version 1): schema `TableShape::schema()`, `ShapedBlockType` for one cell per column,
  `TableRule` for the seven checks; the link checks are `RichTextLinksRule::issuesIn($html, $pointer, 'table')`.
- `SiteBlockContext::uniqueId('table')` gives `table-1`, `table-2` … per page render, also inside columns.
- Default CSS in `resources/assets/css/blocks.css` (`.block-table`, `.block-table__cell--center|end`,
  `.block--variant-striped|compact`). Alignment classes are outside `:where()` so a theme's `th, td` rule can't undo
  them.

## Docs to write

- Block reference: the `table` block, its stored shape and the seven checks.
- Editor how-to (with BL-7.3): *Add a table*.
