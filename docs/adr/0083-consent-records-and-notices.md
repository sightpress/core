# 0083 — Consent records, privacy notices on forms and the age confirmation

- Status: Proposed
- Date: 2026-11-30

## Context

Plan GD-7 and D48. Consent to text messages was two dates on the account (N-3), without the text the person agreed to.
Forms didn't say what they use personal data for, and the contract's `ConsentManager` kept nothing (ADR-0082). Stage-5
gap 8 decided that a `consent_record` table is the source of truth and the account's columns are a copy.

## Decision

- **`consent_record`** (privacy module): account, purpose, version of the text, when it was given, when it was withdrawn.
  A row only ever gets its withdrawal date. A newer text adds a row. `Infrastructure\Privacy\ConsentRecords` reads and
  writes it, shared code so that the user module can use it without depending on the privacy module.
- **Text messages** (`sms.notifications`): `UserRepository` writes the record and the account's columns in one
  transaction. Ticking, unticking and removing the number change it, and so do STOP and START replies: STOP withdraws,
  START after STOP adds a record with the version "START reply". `TextConsent` holds the words and their version; a test
  fails when the words change and the version doesn't.
- **`SiteConsent`** keeps consent for any purpose a module that is on registers, refuses others, and dispatches
  `ConsentChanged` in its transaction. A listener that fails undoes the change, so a copy never disagrees.
  `allows()` (cookies) stays "no": core asks nobody (D49).
- **The copy migration belongs to the user module.** Migrations run in the order of their class names, module by module,
  so on a new site the privacy module's run before `users` exists. Someone who had already withdrawn on the site has no
  date of consent left, so there is no record to copy for them.
- **Withdrawing** is on *My account → Your data*, next to what was agreed to. A purpose whose feature is off can still be
  withdrawn. Erasing a person deletes their records.
- **Notices.** `f.notice()` and `f.submit(…, f.notice_id(form))`: one or two sentences before the button and a link to the
  Privacy Policy; the button refers to them with `aria-describedby`, because screen readers read a button's description
  and mostly ignore a form's. The text says what *this* form's data is for. On registration, invitation, contact, profile,
  picture and mobile number.
- **The Privacy Policy page** (`Privacy\Contract\PolicyPage`): the site's starter Privacy page, or the one chosen on
  *Settings → Privacy*. The link is left out when the reader can't open the page, such as a visitor on a members-only
  site.
- **Age confirmation** (`people.minimum_age`, off): one unticked, required box on self-registration, 13 to 21. The answer
  isn't stored: it proves nothing about a person that the site would need later.

## Consequences

- The blocks of a page are now rendered for a viewer who reads the page's language. Before, the contact form of a page
  in another language was in the site's main one, which the notice made visible.
- Modules with forms of their own can use the same macros; the module contract doesn't promise them yet.
