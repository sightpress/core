# 0095 — Page editors: block documents, refs and the three notations

- Status: Proposed
- Date: 2026-12-06

## Context

D57 adds three optional editors that write a whole page as one document — HTML, Markdown and text only — and save it
back to blocks (`page-editors.md`, stage 6 PE-0 … PE-4). Pages stay stored as blocks: nothing changes in the page
tables, the renderers, the SEO output or the `.md` alternates, and the block view stays the source of truth. Blocks
have no id of their own, the block module's schemas are the only description of a block (module blocks included),
and the existing Markdown output (`renderMarkdown()`, `HtmlToMarkdown`) loses things on purpose, so it can't be used
for editing. Three parsers of untrusted text also need a fixed list of what they accept before the security review
(H-1.2 area 4, H-1.5).

## Decision

### One shared document between the blocks and the codecs

`blocks ⇄ BlockDocument ⇄ HTML / Markdown / text`. `Page\Admin\Document\BlockDocument::open()` gives every block of
the page in one language a **ref** (`b1`, `b2` … in reading order, nested blocks too) and turns it into a
`DocumentBlock`: its type, its looks, its **own data** (the data without the blocks inside it) and its **places**
(`BlockPlaces`): `blocks` for a list of blocks in the data, `columns.2` for the blocks of the second item of a list
(`columns.2.blocks` when an item has more than one list). A codec (`DocumentCodec`) only knows its notation: it writes
a `BlockDocument` out and reads text into `DocumentBlock`s (`ReadDocument`, with its problems and what reading took
out). `DocumentAssembler` turns those back into blocks under the same rules for every codec:

1. A block with a ref whose own data and looks read back the same as when they were written out is **the saved block,
   exactly**, wherever it now is. "The same" is decided by reading the codec's own output again
   (`codec->read(codec->write(document))`), so each codec's normalisation (whitespace, attribute order …) never counts
   as a change. Only content is compared, not the position: a block that only moved is kept exactly.
2. A changed block with a ref is the same block (same `version`) with the new data and the looks written in its marker.
   Default looks written out count as not written.
3. A block without a ref is new. Codecs make blocks without refs from content outside any marker (HTML and Markdown:
   a plain heading becomes `heading`, a table `table`, the rest between them `rich_text`).
4. A ref missing from the whole document is a **removed** block; one elsewhere was **moved** (another list, or out of
   order with the others that stayed in theirs).
5. A ref used twice, a ref that isn't on the page, a type change, a type that isn't installed, a field or place the type
   doesn't have, a look it can't have, a locked block with fields, an unclosed or unreadable marker: **nothing is
   saved** and the document comes back as typed, with each problem's line and block ("Line 12, block 4 (Picture): …"),
   in the error summary, linked to the text area.
6. The result goes through the same block checks, sanitiser and accessibility rules as the block view (`PageSaving`,
   shared with the block view). Their errors are put on the line of the block they are in (`Assembly::problemAt()`).

**Locked blocks.** A block whose type isn't installed, whose schema can't be written as fields (anything but one value
per field, lists of items with one value per field, and lists of blocks; or `TableShape`), or whose data doesn't fit
its schema, is written as its marker only. It can be moved or removed; its data always comes from the saved page,
never from the document.

**Fields** (`FieldLines`) are `name: value` with the schema's property names: `alt`, `images.2.alt` for the second item
of a list (`images.2` alone keeps an empty item's place). Values are text: `yes`/`no` for a box, the number for a number
or media file, the text itself otherwise; names are checked against the schema and values turned back into numbers and
booleans like the block view does, so whether a value is allowed is left to the block checks. Looks are written in the
marker as `key=value` with the stored values.

**The revision.** The form carries a fingerprint of the blocks the document was opened from (`basis`, SHA-256 of their
JSON), not a revision number: refs only mean something against those blocks, and a save from another language or a
page move doesn't change them. A save whose fingerprint doesn't match is refused (409) with the text shown again.

**Saves that remove or replace.** A document that removes blocks, or has no block notation at all (it then replaces
every block of that language, nothing matched), or is empty, asks first: the screen lists each block that goes (name
and first words) and the confirm button carries a token (`DocumentConfirmation::token()`, the fingerprint plus the
normalised text), so a text changed after the question is asked about again. A save that only moves blocks asks
nothing; the message after saving says how many moved.

**Limits.** A document has at most 1,000,000 characters, 1,000 blocks and blocks at most 4 deep; each text block and
table cell is still sanitised on its own (`RichTextSanitizer::MAX_LENGTH`).

### The three notations

The same rules hold in each; only the notation differs. Each has **one escaping rule**.

| | HTML (PE-2) | Markdown (PE-1) | Text only (PE-3) |
|---|---|---|---|
| Block | `<sp-block ref="b4" type="image" spacing="large">` … `</sp-block>` | `::: block image b4 spacing=large` … `:::` | `[Block 4: Picture]` … `[End of block 4]` |
| New block | `<sp-block type="image">` | `::: block image` | `[New block: Picture]` … `[End of new block]` |
| Field | `<sp-field name="alt">…</sp-field>` | `alt: …` | `Alternative text: …` (labels in the admin language the form carries) |
| Nested | `<sp-place name="columns.2">` with nested `<sp-block>` | `@ columns.2` inside, longer fences outside (`::::`) | a `[Column 2]` line, then `[Block 5, Column 2, block 1: Text]`: the line it comes after decides its place, the marker only says where it was |
| Looks | attributes of `<sp-block>` | `key=value` in the marker | `Look, Space above and below: Large` lines right after the marker |
| Text, headings | the sanitiser's elements as they are, `<h2>`–`<h6>` | Markdown; HTML only for `lang`, `abbr` and colours | plain paragraphs, `- ` and `1. ` lists, links as `words <address>` (read back, the link's words are those since the last `.` `,` `;` `:` `!` `?` or bracket); a heading block with a `Level:` line |
| Table | a real `<table>` with `<caption>`, `<thead>`, `align` on heading cells | `caption:` / `row_headings:` lines, then a pipe table, one space each side of a cell | `Caption:`, `First column is headings:`, `Alignment:`, `Columns:`, `Row:` lines, cells split by ` \| ` |
| Escaping | HTML entities: `&lt;sp-block` is text, field values are entity-escaped | a content line that would read as a marker (`:::`, `@ `) starts with `\`; in field values and cells `\n` is a line break, `\|` a bar, `\\` a backslash | a line that would read as a marker starts with `\`; in values and cells `\n` is a line break, `\|` a bar, `\\` a backslash |

Rows and columns of a table have no refs; every table goes through `TableShape` and a row with the wrong number of cells
is an error with its line and the number expected (nothing padded, cut or shifted). Module blocks get the generic field
notation; only core's `table` is written as a table. A nicer notation for a module block (`TextConvertibleBlockType`)
would be a module-interface change with its own ADR.

### The Markdown parser: `league/commonmark` (D58)

Added to core's `require` as `^2` (2.10 at the time of writing). Only its core and table extensions are used; its node
tree is read by the codec and its HTML renderer never is; the `:::` markers and table rows are read from the source by
our own code first.

- **Licences:** `league/commonmark` and `league/config` BSD-3-Clause, `dflydev/dot-access-data` MIT, `nette/schema` and
  `nette/utils` BSD-3-Clause or GPL-2.0/3.0 (we use BSD-3-Clause), `symfony/deprecation-contracts` and
  `symfony/polyfill-php80` MIT. All are GPL-compatible.
- **Maintenance:** The PHP League; 2.x is actively released, with fixes for denial-of-service reports
  (`max_nesting_level`, `max_delimiters_per_line`).
- **Speed** (PHP 8.5 in the dev image, no opcache): a 200-block document (36 KB, 1,180 lines, with twenty 20-row tables)
  parses in about 120 ms. Deep nesting is cheap once `max_nesting_level` is set (5,000 nested quotes or lists: 1 ms).
  The slow input is long runs of unmatched delimiters: 50,000 `*a ` take about 0.9 s and 50,000 `[` about 0.8 s, and
  `max_delimiters_per_line` doesn't change that much.
- **Limits for PE-1:** `max_nesting_level` set; the document is split by our own code at its markers and each text
  block is parsed on its own, at most `RichTextSanitizer::MAX_LENGTH` characters; only a fixed list of node types is
  accepted, anything else is reported, never passed through. H-1.5 fuzzes the codec.

### Editing as a document

- `GET|POST /admin/pages/{id}/as/{editor}` (`PageDocumentHandler`): the page editor with the same fields about the
  page, the document in a plain `<textarea>` (Tab leaves it; no code-editor widget), a hint about the notation, an
  optional notice that can't be dismissed (tied with `aria-describedby`, used by text only), the problems, and a
  preview of the blocks as they will look ("Update the preview" saves nothing). Same permissions as the block view;
  no new permission.
- **Edit as.** Buttons in the page form, the current editor marked with `aria-current`: Blocks and every document
  editor that is on (`PageEditors`, each with a boolean setting, on by default, added with its editor and shown in a
  *Page editors* section of `/admin/settings`). With every editor off, the group isn't shown. A switch with nothing
  changed goes straight there; with changes it asks first: "Save, then edit as …" or go without saving.
- **The remembered editor** is kept in the session (`page_admin.editor`): the block view's address opens it while it
  is on and the person may edit the page (not for an older version, a suggestion on its way in, or `?editor=blocks`).
- **Text only** (`LabelledCodec`, `LossyCodec`): its markers, labels and yes/no are in the person's admin language,
  which the form carries (`labels`), and the British English words are always read too. A label two fields share is
  written by the field's name. It writes no formats, so a changed block loses them (unchanged and moved blocks are
  kept exactly, rule 1): the notice above the text area says so and can't be dismissed, and saving asks first with
  each block and the formats it loses, `lang` named on its own (WCAG 3.1.2). A text block over 50,000 characters
  written without markers becomes several.
- **Cleaning** is never silent: what reading or the sanitiser will take out (a script, an event handler, a picture
  in text, a horizontal line in Markdown) is listed in the same confirmation as removed blocks and lost formats.
- **Turned-off editors** redirect to the block view with a message; a save after the editor was turned off is refused
  (409) with the text shown read-only to be copied.
- **History.** `RevisionDiff` now pairs blocks that are exactly the same but out of order and shows them as moved
  ("Moved here from block 3.") instead of removed and added, for the block view too.

## Consequences

- Every codec is tested by the same property tests (`DocumentCodecTestCase`): every fixture page (the demo pages,
  a starter page, module and locked blocks, nested columns, the table cases including 12 × 100) opens and saves to
  exactly the same blocks; changing one block leaves every other block identical; reordering at the top and into, out
  of and between columns gives the same blocks in the new order; refs used twice, unknown refs and types save nothing.
- PE-0 ships no editor: the *Edit as* group and the settings section appear with the first codec (PE-1).
- Every codec also runs the shared edge cases (no markers, a broken marker, an escaped marker, an empty document, on
  pages with and without blocks) and opens and saves a 200-block page inside a generous time limit; the admin
  performance budgets of H-2.4 and H-2.9 measure the screens end to end.
- A block that is moved *and* changed is shown in history as changed where it now is (or removed and added), not as
  moved; pairing those would need a similarity guess.
- The remembered editor is per session, not per account: signing in again starts in the block view.
- `DemoPages::everyBlock()` is the shared fixture of the demo page and the round-trip tests.
