# 0085 — The generated Privacy Policy, its review and the record of processing

- Status: Proposed
- Date: 2026-11-30

## Context

Plan GD-5: the Privacy Policy, the cookie list and the record of processing (Art. 30) come from what is really on, and
the published page belongs to the owner: it never changes by itself. The starter Privacy page was six hand-written
templates that knew about two features.

## Decision

- **One text.** `PolicyText` renders `@privacy/policy.html.twig` from `PolicyFacts` (controller, data sets and their
  retention, processors, cookies, features that keep nothing) in any site language. The words are in the interface
  catalogues, what modules declare in their own. The six templates are gone: `StarterContent` asks `StarterPolicy`.
- **Person and organisation** differ only where it matters: who is responsible, and "contact me" or "contact us".
- **Transfers:** a country outside the UK, the EEA and Switzerland is one, and so is "not stated" (`ZZ`). The policy says
  what protects it when the processor declares it.
- **The supervisory authority** follows the owner's country: the ICO, the FDPIC, and those of the EEA as the European Data
  Protection Board lists them (checked 2026-11-30). The country is a setting, guessed from the time zone at first. The
  ICO is called by its initials: its legal name is changing.
- **Review.** `PolicyReview` keeps the name and a hash of each fact when the policy was last written or checked, and lists
  what is new, changed or gone. The dashboard says so to people with `settings.manage`. Nothing but a person clears it.
- **The new text is offered, not published.** `ProposedText` adds a version to the page's history without touching the
  page. A live page can't be restored (restoring never publishes, ADR-0028), so any version can now be opened in the
  editor, where nothing changes until the person saves. Blocks other than rich text are kept.
- **Lawful bases** are suggestions and say so until the owner chooses one on the record of processing (gap 4).
- **The record** is one set of tables for the screen, the CSV file and `site:privacy:report` (text, csv, json).
- A dashboard widget that renders nothing isn't shown.

## Consequences

- The text can't know what the owner does outside the site, nor who hosts it; the screens say to add that. It isn't legal
  advice, and the GD-9 reviewer reads it before `1.0.0`.
- Changing the words of the policy itself isn't a fact and doesn't ask for a review.
