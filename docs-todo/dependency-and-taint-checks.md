# Dependency and taint checks (H-1.1)

## What it does

Every pull request, every change to `main` and a run every Monday check that SightPress doesn't use a package with a
known security problem, and that no request value can reach a place where it could do harm (a page's HTML, a
database query, a response header, a file path or an address SightPress fetches). When the Monday run finds a
problem, it opens an issue on the repository. Decision: ADR-0101.

## Who uses it

- **Contributors and module or theme authors**: a red `composer audit`, `npm audit`, `taint analysis` or `CodeQL`
  check on a pull request says what to fix. Run the same checks locally:
  - `composer audit`
  - `composer taint` (core and the repos with PHP code; about two minutes and 2 GB of memory for core)
  - `npm audit --omit=dev` where there is a `package.json`
- **Maintainers**: the weekly issue ("The weekly security check failed") links to the run. A new advisory usually
  means updating the package.
- **Operators**: nothing to do. `roave/security-advisories` stops Composer from installing a package version with
  a known advisory, so `composer update` on a site refuses one.

## Fixing a taint finding

- Escape the value for where it goes (`Html::e()` for HTML, `Html::url()` for a link or a source, `rawurlencode()`
  for part of an address), or take it from a list of allowed values (`Html::choice()`).
- Only if Psalm can't see that the value is safe, put `/** @psalm-suppress TaintedInput */` on the statement, with
  a comment above it that says why.
- In a template, never print a request value with `|raw`.

## Links

- Workflow: `.github/workflows/security.yml`
- Psalm: `psalm.xml`, `tools/psalm/`
- ADR: `docs/adr/0101-dependency-and-taint-checks.md`
