# 0108 — Page cache security review

- Status: Proposed
- Date: 2026-12-10

## Context

The page cache (H-2.1, ADR-0096) answers public pages without rendering them again. A cache like this has two
classic weak points. **Cache poisoning:** an attacker sends a request that differs from a normal one only in
something the key leaves out, and the page made for it is then given to everyone. **Cache deception:** a signed-in
person is tricked into opening an address that looks like a static file, and their personal page is kept for
everyone. The threat model (ADR-0094) asks for a review of the cache before `0.7.0` ships it.

## Decision

Every case below has an integration test (`tests/Integration/Cache/PageCacheSecurityTest.php`) that sends the
attack first, then the request a normal visitor sends, and checks that the visitor gets exactly the page a fresh
render gives (the CSP nonce aside) and that no answer of a cacheable route sets a cookie.

| Case | Result |
|---|---|
| `X-Forwarded-Host`, `X-Forwarded-Server`, `X-Host`, `Forwarded`, `X-Forwarded-Port`, `X-Forwarded-Prefix`, `X-Original-URL`, `X-Rewrite-URL` | Not read by core; nothing from them reaches a page. |
| `X-Forwarded-Proto` | May set the request's scheme (which proxies are trusted is H-1.4's decision). The scheme is in the key, so a page made for another scheme only ever answers requests for that scheme. |
| `Accept-Language` on a single-language site | Changes nothing. On a site with several languages `/` is never kept (it sends people to their language). |
| `X-HTTP-Method-Override` and the like, `_METHOD` | Not honoured; only real `GET` and `HEAD` requests read or fill the cache. A `HEAD` request keeps the whole page. |
| `Accept` asking for several formats | **Fixed.** The key held one format, but pages choose Markdown over HTML while error pages choose JSON over HTML, so `text/markdown, application/json` could leave a JSON "not found" where Markdown readers look. The key now holds both choices. |
| Marketing parameters (`utm_*`, `gclid`, …) | **Fixed.** They are left out of the key so analytics still reads them, but a kept permanent redirect took the first visitor's parameters along to everyone. A request with a query string now never fills the cache, and a kept redirect is made fresh for it. |
| `/account/profile.css`, `/account;.css`, `/account%2Fprofile.css`, `/account/.`, `/account.`, `/about.`, `/admin/pages.css` and similar | Not cacheable routes (or "not found" for everyone); a signed-in answer is never `public` and a SightPress cookie skips the cache. |
| Host with a trailing dot, another case or port | Kept apart, or the same page. |
| `Set-Cookie`, a session's CSRF token, a form's last submission | Never kept: a response that sets a cookie, says `private` / `no-store` or comes from a page with a session form isn't kept, and a cached answer never sets a cookie. |
| Two sites of one tenant (`files` and `database` stores) | The site is in the key and in the pool; a purge of one site leaves the other's pages. |
| The contact form's token on a cached page | Signed for the site and the form, not a visitor (ADR-0096): it works for every visitor of that page and for nobody on another site. |

## Consequences

- A campaign link is answered from the cache when the plain address was kept, but never fills it; the first visitor
  of a page who arrives from a campaign gets it made fresh.
- The format part of the key has four values instead of three; entries kept before the update are never read again
  (the installed version is in the key anyway).
- When H-1.4 decides which proxies may set `X-Forwarded-*`, the tests above keep holding: they don't depend on
  whether the header is trusted.
