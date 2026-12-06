# Page editors (PE-0 … PE-4)

## What it does

Besides the block view, a page can be written as **one document** in an optional editor: HTML, Markdown or text only.
The editor opens the whole page in one language from its blocks and saves it back to blocks, so nothing about how
pages are stored, shown or found changes. The block view is always there.

- **Edit as** (in the page editor's *Content* section): Blocks and every editor that is on. With changes that aren't
  saved, it asks first: save, then switch, or switch without saving. The editor you used last opens next time.
- **Open and save changes nothing.** Every block has a number (its ref, `b4`). A block you didn't change, even one you
  moved, is kept exactly as it was, with all its formatting.
- **Moving blocks**: move a block's text with its markers. Nothing to confirm; the message says how many moved.
- **Removing blocks** asks first and lists each block that goes. **A document without any block notation** (just typed
  or pasted text) replaces every block of the page after the same question; the page's older versions keep the old one.
- **Blocks that can't be written as text** (a module that is off, a block with nested lists) are *locked*: only their
  marker is shown. They can be moved or removed; their content always comes from the saved page.
- **Mistakes save nothing**: an unclosed or misspelt marker, a block number used twice, a field the block doesn't have.
  The text comes back as typed, with each problem's line and block, listed at the top.
- A save against a page whose blocks changed since you opened it is refused, with your text kept to copy.
- **Preview**: "Update the preview" shows the blocks as they will look, without saving.

## The Markdown editor (PE-1)

- **Edit as → Markdown** (setting `page.editor_markdown`, on by default: *Let people edit pages as Markdown*).
- Every block is fenced: `::: block image b4 spacing=large` … `:::`. Text blocks are Markdown, a heading block is one
  `##` line, a table block is `caption:` / `row_headings:` and a pipe table, other blocks are `name: value` lines; a
  columns block has a longer fence and `@ columns.2` before the blocks of each column.
- Plain Markdown outside the markers (or a whole document without markers) becomes headings, tables and text blocks.
- HTML only where Markdown can't say it (`lang`, `abbr`, colours); pictures, horizontal lines and link titles are
  reported as taken out. A table with a row of the wrong length, a line without bars after it or a separator that
  doesn't match its headings is an error with its line, marked or not.
- To write `:::` as text, start the line with `\:::`.

## The HTML editor (PE-2)

- **Edit as → HTML** (setting `page.editor_html`, on by default: *Let people edit pages as HTML*).
- Each block is `<sp-block ref="b4" type="image" spacing="large">` with one `<sp-field name="…">` per field; text blocks
  are their HTML, a heading block one `<h2>`–`<h6>`, a table block a real `<table>` with its `<caption>`; blocks inside a
  block are in `<sp-place name="columns.2">`. The `sp-` elements are read by our own scanner first and never stored.
- Pasted HTML outside the blocks becomes headings, tables and text blocks. Pasted tables are taken apart cell by cell:
  the heading row is the `<thead>` row or a first row of `<th>` only (never guessed), `<tfoot>` rows become the last
  rows, merged cells, nested tables and a second heading row are errors naming the cell.
- What cleaning will take out (scripts, event handlers, `javascript:` links, pictures, unknown elements) is listed
  before saving and has to be confirmed: nothing is dropped silently.

## The text-only editor (PE-3)

- **Edit as → Text only (no formatting)** (setting `page.editor_text`, on by default: *Let people edit pages as text
  only*). A convenience editor for quick plain writing.
- `[Block 4: Picture]` … `[End of block 4]`, `[New block: Table]` … `[End of new block]`, fields as `Label: value` with
  the labels of the block view, in the person's admin language. Looks as `Look, Width: Wide`. Inside columns, a
  `[Column 2]` line before the blocks of that column. Tables as `Caption:`, `First column is headings:`, `Alignment:`,
  `Columns:` and `Row:` lines, cells split by `|`.
- **Both warnings**: the notice above the text area (always there, read with it by screen readers) and, before saving,
  the list of each block and the formats it loses, with *the language of a phrase* named on its own.
- Blocks you don't change, or only move, keep all their formatting.

## Who uses it

Anyone who may edit the page (no new permission). Site admins turn each editor on or off in **Settings → Page editors**
(needs `settings.manage`; audited like every setting). Turning one off changes no page.

## For developers

- ADR-0095. Namespace `SightPress\Core\Page\Admin\Document`: `BlockDocument` (refs, fingerprint), `DocumentCodec`,
  `DocumentAssembler` (the shared rules), `FieldLines` (`name: value` fields), `BlockPlaces` (`columns.2`), `PageEditors`
  (which editors are on, the remembered one), `EditorSwitch`.
- Route `page_admin.document`: `/admin/pages/{id}/as/{editor}` (`PageDocumentHandler`). Saving is shared with the block
  view (`Editor\PageSaving`).
- `RevisionDiff` shows blocks that only moved as moved, in the block view too.
- Tests: every codec extends `tests/Support/Document/DocumentCodecTestCase` (the round-trip properties on every
  fixture page).

## Checks (PE-4)

- Every codec runs the same tests (`DocumentCodecTestCase`): no markers, one broken marker, an escaped marker and an
  empty document, each on a page with and without blocks; a 200-block page opens and saves in well under the admin
  budget (H-2.4, H-2.9 measure it end to end).
- Each setting needs `settings.manage`, is audited like every setting, and is enforced by the server: a turned-off
  editor redirects to the block view, and a save after it was turned off is refused with the text shown back.

## Docs

- How-tos for non-developers are in the docs repo (docs #59): edit a page as Markdown, as HTML, as text only; turn
  page editors on or off.
- Still to write: a reference page with the notation of each editor, with tables (from ADR-0095).
