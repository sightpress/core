# Area 8 — Privacy tooling

- Reviewed: 2026-12-10, H-1.2, core `main` after 0.6.0 (8889268), against
  [ADR-0094](../../adr/0094-threat-model-and-security-review-map.md) area 8. Includes the stage-5 export and erasure
  code.

## What was checked

- *Download your data* (`DataExports`, `ExportBuilder`, `ExportJob`, `DownloadHandler`): the export holds only the
  person's own data; it is built in the background and kept for a limited time; a download needs the person who asked
  for it, signed in; another person's export (`UserDataHandler`) needs `privacy.manage` or `user.manage` (area 3).
- The ZIP (`ZipWriter`): two files with fixed names, `data.json` and `data.html`, so no entry name comes from data.
- `data.html`: a Twig template with auto-escaping and no `|raw`, so nothing in the data can run as markup.
- Erasure (`Erasures`, `PersonEraser`, `ErasureJob`, `CancelErasure`, `DeleteAccountHandler`, `DeleteUserHandler`):
  deleting one's own account needs the password and, when on, two-step (`CriticalActions`); `Erasures::guard()` refuses
  to remove the last active admin (`ErasureRefused`); `BatchedDelete` removes rows in batches; module data goes through
  `PrivacyExtensions`; `InventoryCheck` fails the build when a column that holds a person isn't declared, so no personal
  data is left out of export and erasure.
- `ErasureLog` and `ReapplyErasures`: the log keeps keyed hashes (`ErasureKey`, with a key id), not addresses or names,
  so it can't be read back into who was erased; `ReapplyErasures` erases again, after a backup is restored, only
  accounts with the same number, age and address, and leaves the rest to the operator.
- Consent (`ConsentRecords`, `YourConsents`): a record is never changed except to say when it was withdrawn; a person
  sees their own under *Your data*.
- The generated policy (`PolicyHandler`, `PolicyReview`): its one `|raw` shows `PolicyText`, which core renders from its
  own Twig template with auto-escaping, so what an admin typed stays text.
- `SignedInDevices`: erasure and "sign out everywhere" end the person's sessions in whichever store keeps them, and
  their "Keep me signed in" tokens.

## What was found

- Two findings in released code, handled privately, plus one shared with area 3; described here once their fixed release
  is out.
- Hardening notes went with the private reports.

## Tests added

- None in this pull request: the private findings' tests go with their fixes. Personal data in error pages and logs is
  H-1.8.
