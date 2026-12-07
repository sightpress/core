# Query budgets (H-2.4)

## What it does

Every page type and admin screen has a budget of database statements, checked by an integration test on every engine
of the DB matrix, and no request may run the same statement shape more than five times (the usual sign of loading
things one by one). A change that makes a page slower in this way fails the build. ADR-0096 lists the budgets.

## Who uses it

Contributors to core and module authors who want the same check: `QueryCounter::attach($siteContainer)` then
`QueryBudget::assertWithin($counter, $budget, 'what')` (both test-only, in `tests/Support/Queries/`).

## Raising a budget

Only with a reason in the PR and a note in ADR-0096. Prefer fixing the page: look things up in one query
(`MediaLibrary::files()`, `BlockRenderer::preload()`), read rarely changing answers through the read cache.

## Code and tests

- `tests/Integration/Performance/QueryBudgetTest.php`, `tests/Support/Queries/QueryBudget.php`
