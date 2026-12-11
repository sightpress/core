# 0102 — Shared rate limits and trusted proxies

- Status: Proposed
- Date: 2026-12-08

## Context

Rate limits stop password guessing, code guessing and the misuse of forms and text messages. Until `0.7.0` they lived
in files in each server's cache folder (Symfony's rate limiter over a filesystem cache). Stage 6 asks for more
(ADR-0094, areas 1 and 2; gaps 4 and 5):

- More than one app server: each server kept its own counts, so a load balancer multiplied every limit by the number
  of servers. Limits must follow the session store, as the page cache does (ADR-0096).
- Sign-in attempts were counted per account and client address together. A limit per account from any client and per
  client for any account is needed too, without locking a whole office (one address) out.
- The client address was always `REMOTE_ADDR`. Behind a load balancer or CDN every visitor has the proxy's address,
  so the forwarding headers must be read, but only from proxies the operator names.
- Keys of the counts are kept only as a keyed hash (GD-1); the key needs to be secret on every setup.

## Decision

### Where limits are counted

Rate limits follow `cache.store` (ADR-0096, gap 4), which follows `session.store`:

| `cache.store` | Counts in | Shared by |
|---|---|---|
| `files` | one small file per key in `var/cache/…/rate-limits/<site>`, changed under an exclusive lock | this server |
| `database` | the site's `rate_limit` table (key, window, hits, expiry) | every server |
| `redis` | Redis keys `sp.<site>.rate.<key>:<window>` with their own expiry | every server |

A store only adds hits in one step (`UPDATE … SET hits = hits + n`, `INCRBY`, a locked file) and gives back the
current and the last window's counts. Our own `WindowLimiter` turns that into a fixed or sliding window the way
Symfony's does, adds a hit before it checks it and gives a refused hit back, so neither two requests at the same
moment nor two servers can both pass the last free try. Symfony's limiter interface stays, so the callers didn't
change. A shared store that fails (Redis down) falls back to this server's files, logged; a limit is never skipped.
Counts whose time is up are removed by the daily cache job. Limits are per site.

The key of every count is a policy name and an HMAC of the key (an email address and client address, an account id).
The HMAC key comes from `APP_SECRET`; without it, from a random key made once and kept in the cache folder (each
server then has its own, so shared limits need `APP_SECRET`, as sessions already do; `system:check` says so).

### Keyed by account and by client

- Sign-in: `sign_in` (account and client, 5 per 15 minutes, reset by the right password), `sign_in_account` (the
  account from any client, 10 per 15 minutes) and `sign_in_client` (the client for any account, 30 per 15 minutes,
  so an office behind one address still signs in). Wrong tries for an unknown address count under the address typed.
- Codes (password reset, sign-up, email and phone changes, two-step, invitations): `verification_check` (client, 10
  per 15 minutes), the new `verification_check_target` (the address the code was sent to, from any client, 10 an
  hour), and five tries per code, after which even the right digits don't work. Asking for codes keeps
  `verification_target` and `verification_client`, and a minute between two codes.
- The client of a limit is its IPv4 address, or its IPv6 `/64` (one home or phone gets a whole `/64`).

The per-account limits mean a botnet can keep an account's owner from signing in while it guesses; a password reset
by code still works, and the limit ends 15 minutes after the guessing stops. We prefer that to unlimited guessing.

### Text messages

On top of the N-2 limits (per number, client, account and site each hour, and the monthly budget): a **daily cap**
per site (`sms.daily_cap` in `config/tenant.php`, 200 message parts by default, `site:sms:set --daily-cap=` per site, which like the rest of that command sets the whole provider at once,
0 = none). Once reached, nothing more is sent until midnight UTC, codes included, and everyone with `sms.manage` gets
one email that day (no number, no message text); *Text messages* in the admin shows today's count. Premium-rate,
shared-cost and other numbers that aren't mobile are refused before anything is sent (N-2). Changes to the cap are
`SettingsChanged` events, so they are audited (actor `cli` from the command).

### Trusted proxies (gap 5)

`trusted_proxies` in `config/tenant.php`: a list of IP addresses and CIDR ranges, empty by default, checked at boot.
`TrustedProxyMiddleware` runs before everything else. Only from a listed address does it believe `Forwarded` (RFC
7239) or else `X-Forwarded-For`, `-Proto` and `-Host`: the visitor is the first address from the right that isn't a
listed proxy; scheme and host become the visitor's (the host must still be a configured site domain, or the site
resolver answers 404 as before). From anywhere else the headers are ignored, and the scheme comes from the web server
(`HTTPS`), not from a forged `X-Forwarded-Proto`. `ClientAddress` is the one place every reader of the address uses:
rate limits, sign-in, password reset, registration, invitations, search, the contact form and analytics.

When forwarding headers arrive from a private or local address that isn't listed, the address and time are written
(at most every ten minutes) to a small file in the cache folder, and `system:check` warns for a week: "Requests came
through a proxy at … that isn't in trusted_proxies". It also says where rate limits are counted and which proxies are
trusted.

## Consequences

- Two app servers in the skeleton compose share every limit with `database` and with `redis` (tested by
  `tests/multi-server.sh` with a cache folder per server, and in core by two kernels with separate cache folders).
- One more table, `rate_limit`, in every site's database (a portable migration). Counts in the old filesystem cache
  are not carried over: limits start again once after the update.
- A rate-limited page reads and updates its count in the database: search's query budget goes from 19 / 8 to 21 / 10
  statements, cold / warm (ADR-0096).
- An operator behind a TLS-terminating proxy that relied on PHP believing `X-Forwarded-Proto` must list the proxy in
  `trusted_proxies`, or pages are built with `http://` addresses; `system:check` warns. The upgrade notes say so.
- The brute-force, timing, SMS and session tests of H-1.4 keep running in CI.
