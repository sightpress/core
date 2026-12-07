# Admin at scale (H-2.9)

## What it does

The admin screens read the same on a site with ten pages or ten thousand: nothing loads every page, person or file.

- **Pages** (`/admin/pages`): one level of the tree at a time (`?under=<id>`), with a breadcrumb and a count of the
  pages under each page; 50 pages per screenful with *Previous* / *Next* links. Filters (state, text in a title in any
  language, only my pages) give a flat list sorted by title or by last change, also 50 at a time.
- **Start a new page** and the editor's **Move to**: the places offered are the top level, the pages there and, after
  a search by title, up to 20 pages that match (never the page itself, a page under it, or the trash).
- **People** (`/admin/users`): 50 people per screenful, sorted in the database by any column.
- **Media** (`/admin/media`): already 48 files per screenful.
- **Dashboard**: the analytics widget reads the daily figures and counts today's page views and visitors in the
  database, instead of reading every visit of the day.
- **The editor on a long page** (200 blocks): one status message for the whole page (nothing per block that could
  flood a screen reader), each change announced once, focus kept on the moved block's button.

## Who uses it

Everyone who uses the admin panel; nothing to set up. Operators of large sites: see ADR-0096 for the numbers.

## Accessibility

Everything works without JavaScript: levels, screenfuls and searches are plain links and GET forms. Pagination is a
`nav` landmark (*Pages of the list*) with the current page marked `aria-current`; the breadcrumb is a `nav`
(*Where you are in the site*). After *Find pages* in the editor, focus goes to *Move to*.

## Code and tests

- `src/Page/Admin/PageRows.php` (the list's queries), `PageListHandler`, `NewPageHandler`, `PageEditorScreen::place()`
- `src/People/PeopleTable.php`, `UsersHandler`; `AnalyticsStore::viewTotals()`
- `tests/Integration/Performance/AdminAtScaleTest.php` (2,000 pages, 2,000 media, 300 people), `QueryBudgetTest`
- `tests/A11y/admin-at-scale.spec.ts` (copy `scale`, port 8038)
