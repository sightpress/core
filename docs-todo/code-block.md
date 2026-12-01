# Code (BL-4)

## What it does

The **Code** block shows a snippet, in one or up to ten languages. Readers pick the one they use, and the other code
blocks of the site follow.

- **Shown exactly as written.** `<script>` in a snippet is text, never run. Spaces and line breaks are kept, and
  `{{ … }}` is never replaced.
- **Tabs.** Arrow keys, Home and End move between the languages. Without JavaScript every version is on the page, after
  its name. The choice stays in the reader's browser (no cookie, nothing is sent).
- **Copy button.** Says "Copied". Line numbers are never copied; from a *Shell session*, only the commands are.
- **Highlighting** helps the eye and nothing depends on it: bold and italics say the same as the colours, which have
  enough contrast in light and dark mode. Highlighted lines have a border and say so to screen readers.
- **Long lines** scroll sideways in a region you can reach with the keyboard, or wrap if you choose so.
- **Publish checks:** two versions with the same name stop publishing; a plain text version among several gets a
  warning.
- The field in the editor is a plain text area in a monospace font. Tab leaves it, as anywhere else.

## For developers

- Block type `code` (block module). See ADR-0088 and, for modules, ADR-0079 (`addCodeLanguage()`).
- `SightPress\Core\Content\CodeLanguageCatalogue`: the languages of a site; `tokens()` always gives the code exactly.
- `resources/assets/js/code.js`: tabs, the kept choice (`sightpress_code_language`) and the copy buttons.
- Themes may bring `code-*` colours (all or none) and `typography.family-mono`, which must end with `monospace`.

## Still to write in the docs

- Reference: the fields and the languages. How-to (non-developers): show code on a page.
