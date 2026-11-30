# 0084 — Erasing accounts: the waiting time, the tombstone and the erasure log

- Status: Proposed
- Date: 2026-11-30

## Context

Plan GD-4, D44 and D46: people delete their own account, admins and the console can too, pages and the audit log stay, and
a restored backup must not bring anybody back. ADR-0075 and the providers (GD-1) decide what happens to each data set.

## Decision

- **Asking** adds a `privacy_request` of the kind `erasure`, deactivates the account, ends its sessions and its "Keep me
  signed in" tokens, and emails the person, without a link. `schedule:run` erases it after `privacy.erasure_grace_days` (7).
  An account nobody can sign in to yet goes on the next run: there is nobody to change their mind.
- **Cancelling:** signing in with the right password (`DeactivatedSignIn`, dispatched by the sign-in), an admin, or
  reactivating the account. `was_active` remembers whether the account could sign in before: one an admin had deactivated
  can't be brought back by its owner's password.
- **The only admin who can sign in is refused**, when asking and again when erasing (two admins can ask at once; then the
  one whose turn comes first stays and can sign in again). An admin is someone with `settings.manage`.
- **Erasing** is one database transaction over the providers of *every* module of the tenant, also those turned off on the
  site, because turning a feature off keeps its data. The audit log is next to last (it reads the names from the
  account), the account last. A failure changes nothing and is tried again an hour later; only its kind is logged. A
  module that can't be loaded can't erase its data: `system:check` already reports it.
- **Other people's rows stay.** Texts and codes are found by the number's or address's hash, so rows another account owns
  (a number that changed hands) are left alone, as in the export.
- **The tombstone** is the person's own row (ADR-0075). `effectiveName()` is *Former user*, which templates translate
  with `person_name`. It isn't in the list of people and can't be opened or reactivated.
- **Starter pages:** the setting they are made from holds the first admin's name and address; both are cleared. Page text
  and contact form recipients belong to the site (D46); the confirmation pages say so.
- **Anonymous sessions** that hold the address (a code being waited for) are deleted from the database store. The file and
  Redis stores can't be searched; theirs end with the idle timeout.
- **`erasure_log`:** account id, HMAC-SHA256 of the address bound to the site, key id, date. Restoring an older backup takes
  the newest rows away, so the list is also a file in the site's storage (`privacy/erasures.jsonl`), and
  `site:privacy:reapply-erasures --from=` takes a copy kept elsewhere for when the storage was restored too.
- **Erasing again** needs the same id, an account made before the erasure, and the same address. The date keeps someone
  new, who got the number after the restore, safe. A different address or an unknown key is reported, not erased,
  unless the operator says `--include-uncertain`.
- Deleting an account needs the password and is a critical action (N-6).

## Consequences

- The list of erased accounts is kept for good: backups have no known end. It holds nothing that says who they were.
- Modules erase files inside the transaction. Their `erase()` must be safe to run twice, as the contract says.
