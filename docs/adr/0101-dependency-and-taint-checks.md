# 0101 — Dependency and taint checks

- Status: Proposed
- Date: 2026-12-10

## Context

The threat model (ADR-0094) lists the places where input could do harm: HTML, SQL, response headers, file paths and
outbound requests. Reviews find what is there today; they don't stop a new mistake, or a new advisory for a package
SightPress already uses. Every repository (`core`, `module-interface`, `theme-interface`, `skeleton`, `theme-default`,
`module-template`, `theme-template`) needs the same checks in CI, on every pull request and once a week, so a problem
shows up before a release and an advisory published on a quiet week still reaches someone.

CodeQL doesn't analyse PHP. PHPStan is the type checker and has no taint analysis; Psalm has one, and parses PHP 8.5.

## Decision

### Dependencies

- `roave/security-advisories` (`dev-latest`) is a development requirement of every repository with a
  `composer.json`: Composer refuses to install a version that has a known advisory.
- `composer audit` runs on every pull request, on `main` and every Monday (the `composer audit` check of the
  `Security` workflow). Composer's resolution is done without a lock file, as CI always does, so the audit covers what
  a new install would get.
- `npm audit --omit=dev` runs where a `package.json` exists (core, the default theme). The npm packages in core are
  only test tools (Playwright, axe, Lighthouse): their high and critical advisories are reported as a warning, not
  failures, because they never reach a site.
- When the weekly run fails, the workflow opens an issue, or comments on the one already open, with a link to the run.

### Taint analysis

- `composer taint` runs Psalm in taint analysis mode only (`psalm.xml`, the most lenient error level: PHPStan keeps
  checking types). It runs in the `taint analysis` check with **no baseline**.
- Sinks: SQL in DBAL and ORM query builders and `Connection::insert()`/`update()`/`delete()` table names
  (`tools/psalm/sinks.phpstub`), `executeQuery()` and the other DBAL queries (the Doctrine plugin), `header()` and
  PSR-7 response headers (name and value), file paths, outbound URLs (the Symfony HTTP client) and HTML.
- Twig: core's templates are analysed with the Symfony plugin's Twig analysis, named the way the modules render them
  (`@search/results.html.twig`, `tools/psalm/TwigTemplatesPlugin.php`). What an HTML template prints unescaped — a
  `|raw` print of a value from a request, for example — is a finding at the template
  (`tools/psalm/TwigTemplateAnalyzer.php`). Plain text templates (the text part of emails) are not HTML sinks.
- A finding is fixed where it can be: the value is escaped (`Html::e()`, `Html::url()` refuses `javascript:` and
  other schemes), or taken from the list of allowed values (`Html::choice()`) rather than passed on. Where Psalm can't
  see that a value is safe (a value checked against a pattern, a path checked with `realpath()`, a header SightPress
  made itself), the statement gets `@psalm-suppress TaintedInput` with the reason in a comment above it. Helpers that
  return checked values say so with `@psalm-taint-escape` (`LocaleCode::normalise()`, `Html::richText()` for rich text
  `RichTextSanitizer` cleaned when it was saved).
- The other repositories run the same analysis on their own `src/`.

### CodeQL and workflows

- CodeQL (`security-extended` queries) analyses the JavaScript (admin, previews, theme scripts, the Playwright tests)
  and the workflows themselves (`actions`: script injection from pull request titles and branch names, untrusted
  checkouts in privileged workflows). A finding fails the check and shows in the security tab.
- Every action is pinned to a commit SHA, with its version in a comment. Dependabot only updates GitHub Actions; the
  Composer and npm dependencies are updated by hand, with the advisories above as the alarm.
- The security workflow's checkouts don't keep the token (`persist-credentials: false`).

## Consequences

- A pull request that adds a vulnerable package, prints a request value with `|raw` or puts a pull request's title in
  a shell command fails a check before review.
- The `Security` workflow's checks are new: an admin adds `composer audit`, `npm audit`, `taint analysis` and the
  CodeQL checks to the branch protection rules once they are green on `main`.
- A suppression is a decision someone must be able to read: each one names why the value is safe. They are reviewed
  with the area they belong to (H-1.2).
- Psalm follows a value through a whole session or array, so it reports paths that can't happen; the escape
  annotations and suppressions above are the price. A Psalm upgrade can find new paths: it is a normal pull request
  that fixes or explains them.
