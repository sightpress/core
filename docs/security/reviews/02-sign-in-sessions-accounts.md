# Area 2 — Sign-in, sessions and accounts

- Reviewed: 2026-12-09, H-1.2, core `main` after 0.6.0 (8889268), against [ADR-0094](../../adr/0094-threat-model-and-security-review-map.md) area 2.

## What was checked

- `LoginHandler` and `SignIn`: the session is regenerated on sign-in and bound to the site and a stamp of the password
  hash (`hash_equals`); every failure gets the same answer, and "not confirmed yet" is shown only with the right
  password.
- `SessionAuthenticator`: a deactivated account or a stale stamp signs the session out; the remember-me cookie is
  consumed, the account's status checked and the token rotated.
- `RememberTokens`: selector + SHA-256 of the validator, `hash_equals`, expiry, deleted on use; `__Host-` cookie,
  `HttpOnly`, `SameSite=Lax`.
- `SessionMiddleware`: ids must match `^[A-Za-z0-9_-]{43}$`, an unknown id gets a new one (no fixation by a chosen
  id), `__Host-` cookie, `HttpOnly`, `Lax`, `Secure` over HTTPS, the old id deleted on regeneration.
- `DatabaseSessionStore` and `RedisSessionStore` store only a SHA-256 of the id; `FileSessionStore` names files by
  hash (no path traversal).
- Sign-out everywhere: `PersonSessions` and the password stamp work the same with every store;
  `ChangePasswordHandler` and `PasswordReset::complete()` call `RememberTokens::forgetUser()`.
- `VerificationCodeStore`: HMAC over purpose, address and code, `hash_equals`, attempt limit, expiry, single use by a
  conditional update. `CodeSession`: the pending address is bound to a purpose; the proved state is cleared after use.
- `PasswordReset`: the code's account must be the typed address's account (or the number's owner for reset by text);
  reset by text is refused for admin-level accounts and while two-step is on; a setup code works only for a pending
  account.
- `EmailChange`, `ChangeEmailHandler`, `ChangeEmailCodeHandler`: password required, the code's account must be the
  signed-in one, the new address re-checked as free on confirmation, the old address told.
- `InvitationCodeHandler` and `AcceptInvitationHandler`: code checked for its purpose and address, proof lasts an hour,
  session regenerated, an existing address refused.
- Two-step: `StepUpGate`, `StepUpMiddleware`, `StepUpSession` (bound to a hash of the session id, 10 minutes),
  `ConfirmHandler`, `ContinueHandler` (secrets left out of the held form), `SecuritySettingsHandler` (turning two-step
  on needs one's own number and a code), `CriticalActions`.
- `RoleSafety` and `RegistrationRole`: the sign-up role is re-checked as sign-up-safe for each new account; `admin`
  never is.
- `TenantDomainRegistration` with `SelfRegistration`: the domain is taken after the last `@`.
- `ReturnTarget`: only paths starting with one `/`; `//`, `/\`, backslashes, whitespace (tab, CR, LF, VT) and
  `/login`/`/logout` refused; the `Referer` used only when its host is the request's.
- `CsrfMiddleware` and `CsrfTokens`: Slim Guard tokens in the session; public forms use a signed token plus
  `Sec-Fetch-Site`/`Origin`; only `/_sms/webhook` is exempt; signing out is a POST with a token.
- `PasswordHasher` (argon2id, a dummy verify when there is no hash) and `PasswordPolicy`.

## What was found

- Three findings in released code, handled privately (one is shared with area 1); each is described here once its
  fixed release is out and its advisory is published.
- Hardening notes (the purpose of a proved code, clearing the whole session when the password stamp no longer
  matches, control characters in return paths) went with the private reports.

## Tests added

- None in this area's pull request: each private finding's test goes with its fix. Rate limits, brute force, timing
  and session fixation are H-1.4.
