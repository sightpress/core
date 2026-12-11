# Area 9 — Operator surface

- Reviewed: 2026-12-10, H-1.2, core `main` after 0.6.0 (8889268), against
  [ADR-0094](../../adr/0094-threat-model-and-security-review-map.md) area 9, and the skeleton's Docker images and nginx
  configuration at its 0.6.0 release.

## What was checked

- `config/tenant.php` (`TenantConfigLoader`, `TenantConfig`): every key is validated at boot and a wrong value stops the
  tenant with `TenantConfigException`, which names the setting and how to fix it.
- Secrets: `SecretBox` encrypts site DSNs and provider keys with `APP_SECRET`; a site can't be opened without it. Public
  form tokens are refused without a secret (`FormTokens`).
- Error pages (`ErrorHandlingMiddleware`, `ErrorResponder`, `HtmlErrorRenderer`, `JsonErrorRenderer`): details and
  traces only in debug mode; production pages say what happened in plain words, with no paths or values. Personal data
  in errors and logs is H-1.8.
- `SecurityHeadersMiddleware`: a nonce-based Content-Security-Policy, `nosniff`, frame and referrer rules, HSTS over
  HTTPS.
- `system:check` (`SystemCheckCommand`, `SessionStoreCheck`, `ServerLimitsCheck`, `DirectUploadCheck`, `PolicyReport`):
  what each check reports, and that none of them prints a secret.
- `LoggerFactory`: logs go to the file or stream set in `log.path` (in containers, `php://stderr`), not to the web root.
- The skeleton: nginx's root is `public/`, so `var/`, `config/` and `.env` are outside it; only `/index.php` goes to PHP
  and any other `.php` address answers 404; `server_tokens off`; PHP runs with `expose_php=Off`.

## What was found

- One finding in released code (the skeleton), handled privately; described here once its fixed release is out.
- Hardening, filed as issues for 0.7.0 ([#185](https://github.com/sightpress/core/issues/185),
  [#186](https://github.com/sightpress/core/issues/186)): `system:check` should warn about debug mode in production
  and a weak `APP_SECRET`; two helpers should refuse to work without `APP_SECRET` instead of using a fixed key (not
  reachable today, because no site opens without the secret).
- Trusted proxies (which forwarded headers to believe) are H-1.4, a known weakness until it lands (ADR-0094).

## Tests added

- None in this pull request: the private finding's tests go with its fix.
