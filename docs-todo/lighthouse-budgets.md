# Lighthouse budgets and interaction timing (H-2.7)

What it does: every change to core is checked for speed the way people feel it. Lighthouse loads every kind of public
page of the demo site three times on a phone and on a desktop setting, and the middle run must score at least 90 for
performance, 100 for accessibility and SEO and 95 for best practices, show the main content within 2.5 s, move the
layout less than 0.1 and block the page for under 200 ms. Each page also has a size budget per kind of file. A second
test clicks and types on the public site and in the page editor and checks every answer comes within 200 ms.

Who uses it: core and theme developers (CI). Operators and editors don't set anything up.

Developers:

- Run them locally against a demo site in the skeleton (production mode, like CI):
  `SIGHTPRESS_SKELETON_SITE_URL=http://127.0.0.1:8080 npx playwright test -c playwright.skeleton.config.ts`
  and `npx playwright test tests/A11y/interaction-timing.spec.ts`.
- Reports: the `lighthouse` artifact of the Accessibility workflow (`summary.md` and an HTML report per page and
  screen), or `test-results/lighthouse/` locally.
- Raising a budget needs a reason in the PR and a note in ADR-0096.

Theme authors: theme-default and theme-template run Lighthouse on their preview page (performance at least 95):
see the performance guide (H-2.10).

Code and tests: `tests/A11y/lighthouse-budgets.spec.ts`, `tests/A11y/interaction-timing.spec.ts` (copies
`publictiming` on 8036 and `timing` on 8037), `.github/workflows/a11y.yml`, ADR-0096.
