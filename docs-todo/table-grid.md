# The table grid and its history (BL-7.3)

The table block's own control in the block view, and tables in *Older versions*. This completes the table
(`page-editors.md`, *First: the table block*); the page editors of stage 6 build on it.

## What it does

- **A new table** has 2 columns and 2 rows.
- **Columns** each have a group ("Column 2 of 3") with the heading, the alignment and **Move left**, **Move right**,
  **Remove**. **Cells** is a real table of text areas, each named by its row and column ("Row 2, Opens"), with each
  row's **Move up**, **Move down**, **Remove** in its last cell. **Add a row** / **Add a column** add one at the end.
- Every button sends the form (works without JavaScript), says what changed in the live region and moves focus: to
  the new row's first cell, the new column's group, or the same button after a move.
- **Removing a row or column with text asks first**, quoting the text, with *Remove …* and *Keep …* buttons.
- **History:** columns are paired by heading, then rows by their cells, their first cell, then their place. A row
  added at the top is one added row; a changed cell is named "Row 3, Opens"; rows and columns out of order say where
  they were.

## For developers

- `Block\Contract\TableShape` (moved from `Block\Table`), with `is()` and `blank()`; `Block\Contract\TableEdit` for
  add / move / remove of rows and columns and the text in them.
- `ControlKind::Table`; `BlockFormView` builds the grid node (`columns`, `rows`, `cells`) for a block whose schema
  `TableShape::is()`.
- `BlockOperation::TABLE` ops: `row-add|up|down|remove`, `column-add|left|right|remove`, `…-remove-confirmed`,
  `keep-row|keep-column`. A removal with text returns an `OperationResult` with a `TableConfirmation`.
- `Page\Revision\TableDiff`; `DiffRow::MOVED`.

## Docs to write

- Done in the docs repo: `how-to/add-a-table.md`, the *Tables* box in `how-to/plan-a-site.md`.
- Screen reader check (NVDA, JAWS, VoiceOver) of the grid and the public table: caption, size, headings announced
  when moving between cells.
