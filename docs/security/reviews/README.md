# Security review notes

One note per area of the threat model and review map
([ADR-0094](../../adr/0094-threat-model-and-security-review-map.md)), written by the H-1.2 review of `0.7.0`. Each
note lists what was checked (by the class that does it), what was found and the tests added.

Findings in code that was already released are reported privately (see `SECURITY.md`) and fixed in a patch release
first. A note only counts them until then; it describes them once the fixed release is out and its advisory is
published. Findings in code that was not released yet are fixed in the same pull request as the note.

Deeper tests of some areas are separate tasks, and the notes point to them rather than repeat them: upload fuzzing
(H-1.3), accounts under attack (H-1.4), input fuzzing and output escaping (H-1.5), the outbound request guard (H-1.6),
the assistant and prompt injection (H-1.7), personal data in errors (H-1.8) and the page cache (H-1.9).

| Area | Note |
|---|---|
| 1. Tenant resolution and isolation | [01-tenant-isolation.md](01-tenant-isolation.md) |
| 2. Sign-in, sessions and accounts | [02-sign-in-sessions-accounts.md](02-sign-in-sessions-accounts.md) |
| 3. Authorisation | [03-authorisation.md](03-authorisation.md) |
| 4. Content | [04-content.md](04-content.md) |
| 5. Media and uploads | [05-media-uploads.md](05-media-uploads.md) |
| 6. Themes and modules | [06-themes-modules.md](06-themes-modules.md) |
| 7. Assistant, SMS, search, analytics, contact form and mail | [07-assistant-sms-search-analytics-mail.md](07-assistant-sms-search-analytics-mail.md) |
| 8. Privacy tooling | [08-privacy-tooling.md](08-privacy-tooling.md) |
| 9. Operator surface | [09-operator-surface.md](09-operator-surface.md) |
