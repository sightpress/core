# 0088 — The code block

- Status: Accepted
- Date: 2026-12-01

## Context

BL-4 adds `code`: the same snippet in one or more languages, for documentation and tutorials. ADR-0079 is its contract
for modules; `tempest/highlight` was chosen earlier, to be checked here.

## Decision

- **Library checked.** `tempest/highlight` 2.30: MIT, last released in October 2026, PHP 8.4+, no dependencies. 2,000
  lines take 0.01–0.04 s (Twig 0.4 s). It returns HTML; `TempestHighlighter` reads only its text and classes, so the
  library never prints anything. It removes or hides its own marks (`{: … :}`), which would change code that holds
  them.
- **The code is always shown exactly.** `CodeLanguageCatalogue` joins a highlighter's tokens and compares them with the
  code; when they differ, or the highlighter fails, the code is one plain token. Modules' highlighters go through the
  same check.
- **Stored as plain text** (`format: code` in block schemas: no control characters but tabs and line breaks, and the
  editor shows a monospace text area that Tab leaves). Escaped when it is shown. Never a placeholder.
- **Versions.** Without JavaScript every version is on the page after its name. `code.js` makes WAI-ARIA tabs of them,
  with automatic activation. The choice is kept per site in local storage for a year (declared in the cookie list as
  strictly necessary: it is only kept when the reader picks a tab), never sent anywhere.
- **Colours are decoration.** The palette is core's, or the theme's `code-*` colours, each 4.5:1 on both code
  backgrounds. Keywords and types are bold, comments and attributes italic. Highlighted lines have a border and a note
  for screen readers.
- **Copying.** Line numbers are drawn by CSS and the note is left out, so neither is copied. A `shell-session` copies
  its commands without prompts and output. The result is said in a status.

## Consequences

- Code is highlighted each time a page is drawn until pages are cached (H-2, `0.7.0`).
- A language whose module is turned off still shows its code, as plain text; the editor asks for another language when
  the page is saved.
