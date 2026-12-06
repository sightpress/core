# The security model (H-1.0, for the H-1.10 docs)

## What it does

SightPress is checked for security one area at a time. ADR-0094 lists what it protects (accounts, sessions,
personal data, the separation between sites, content, files and secrets), who might attack it, where the boundaries
are, and the nine areas the reviews work through, each with its entry points and the controls already in place.

## Who uses it

- **Operators**: what SightPress does for them and what they must do themselves (TLS, the server, the cloud
  account, `APP_SECRET`, backups, updates).
- **Module and theme authors**: what core checks for them (route permissions, escaping, the outbound allow-list) and
  what stays their job.
- **Security researchers**: what is in scope and how to report a finding (`SECURITY.md`).

## Notes for the docs page

- Write `docs/security/` from ADR-0094 in plain language, without the "To check" points and without exploit detail.
- Say plainly what's out of scope: the operator's own server and cloud account, and third-party modules and themes
  beyond the contract boundary.
- Until trusted proxies and shared rate limits land, say that rate limits count per server and use the address the
  server sees.
- Link the non-dev guide `keep-your-site-secure.md` (H-1.10).

## Code and tests

- `docs/adr/0094-threat-model-and-security-review-map.md`
