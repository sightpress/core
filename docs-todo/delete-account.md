# Deleting an account (GD-4)

**What:** people delete their own account; people who manage users or privacy delete others'; the operator uses the console.
What the person wrote stays, under *Former user*. This isn't legal advice.

**For everyone:** *My account → Delete your account* lists what is deleted, what stays without names and what stays as it is,
and asks for the password (and a code by text while two-step confirmation is on). You are signed out everywhere and get an
email. To keep the account, sign in within the waiting time (7 days unless the operator chose another). Then it is erased
and an email says so.

**For people who manage people or privacy:** *People → (person) → Data → Delete the account*: after the waiting time, or now.
Both need a tick. A deletion that waits can be cancelled on the same page, and reactivating the account cancels it. An
account that was already deactivated can't be brought back by its owner.

**Nobody deletes the only admin who can sign in.** Make someone else an admin first.

**What stays:** pages, files and the history of the audit log (without names, addresses or numbers), and what is written in
page texts. Contact forms keep sending to the address in them: change it first.

**For operators:**

- `site:user:erase <site> <email>` (waits), `--now` (at once), `--cancel`. They print the account's number, never the address.
- `privacy.erasure_grace_days` in `config/tenant.php` (0–30, default 7).
- `PRIVACY_ERASURE_KEY`: at least 32 random characters, kept with the keys of the backups.
- After restoring a backup: `site:privacy:reapply-erasures <site>`. If the site's storage was restored too, give it a copy of
  `privacy/erasures.jsonl` kept elsewhere: `--from=<file>`. Accounts it isn't sure about are listed, not deleted;
  `--include-uncertain` deletes them too.
- `system:check` notes when the list has a key that isn't known any more.

**Accessibility:** plain forms, an error summary that gets focus, nothing depends on JavaScript.

**Code and tests:** `src/Privacy/Erasure/`, ADR-0084, `tests/Unit/Privacy/Erasure/`, `tests/Integration/Privacy/DataExportTest.php`,
`tests/A11y/delete-account.spec.ts`.
