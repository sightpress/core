# 0082 — No third parties and no cookies for visitors who only read

- Status: Proposed
- Date: 2026-11-30

## Context

Plan GD-6 and D49: core sets only strictly necessary cookies, and none for an anonymous visitor who only reads, so no
consent banner is needed. Two things broke that. The contact form's CSRF token came from the session, so a page with a
contact form set a cookie (stage-5 gap 3), and looking for what the last submission left stored an empty list, which
also started a session. The Content Security Policy already kept other servers out, but nothing proved it, and the
theme checks accepted a theme that needs them.

## Decision

- **A signed token for public forms.** `Http\Csrf\FormTokens`: an HMAC-SHA256 over the site, the form's id and when it
  was made (rounded down to a quarter of an hour), with a key derived from `APP_SECRET` and the site. It works for 25
  hours, longer than the 20 hours of WCAG 2.2.1, and is sent as `form_token`. `CsrfMiddleware::PUBLIC_FORMS` lists the
  addresses that take it, only for `POST`, instead of the session's token: today `/contact-form`. Anything that acts for
  an account keeps the session's token.
- The token isn't bound to a visitor (that needs a cookie), so it doesn't stop someone who fetches one and puts it in
  a form elsewhere. The middleware therefore also refuses a form that the browser says came from another site:
  `Sec-Fetch-Site` must be `same-origin` or `none`; without it, the host of `Origin` must be the site's. Browsers that
  send neither are judged by the token alone. The hidden field and the `contact_form` limit against spam stay.
- **A session starts only to remember something:** signing in and the other account pages (`/login`, `/register`, the code
  pages …), whose forms keep the session's token, and a contact form that was sent, until the page has shown its
  errors or its thanks. Then the session is empty, so it is deleted and its cookie ends. `SessionMiddleware` marks that
  response `private, no-store`, because it shows what the session held.
- **Caching.** A page with a form is `private, no-cache`: it was never cached before, and a browser that kept it would
  show the old form after the redirect instead of the errors.
- **Consent.** `Infrastructure\Privacy\SiteConsent` is the site's `ConsentManager` and no module can replace it. It is
  inert: `allows()` and `hasConsented()` are always false, so a module's cookie that needs consent is never set, and
  there is no banner. `record()` fails rather than losing a consent; GD-7 adds the `consent_record` table.
- **Themes.** `ThemeRemoteAssets`, part of `ThemeChecker`, refuses remote `@import`, `url()`, `src()` and `image-set()` (CSS,
  `<style>`, `style`, SVG, `theme.json`) and remote scripts, fetching `<link>`s, images, frames and media in templates,
  with the file and the line. This is also the remote-asset half of themes.md TC-2.
- **The policy stays as it is** and is now pinned by tests on every kind of page: the site, its CDN for files, and the
  embed block's three providers in `frame-src` (ADR-0074). The providers are listed on every page, but a page holds no
  frame until the reader asks for one, which the browser tests check before and after.

## Click to load: the pattern for anything from elsewhere

The `embed` block is the reference. A feature that shows something from another service must:

1. send no request to it, not even `preconnect` or a thumbnail, before the reader presses a button;
2. say in text who the service is and what it learns, with a link to its privacy policy;
3. give a plain link to the original, which is all there is without JavaScript;
4. use a real `<button>`, title the frame, and move focus to it;
5. remember nothing. Remembering the choice is storage that needs a `ConsentPurpose`.

The service's origin must be in the policy's `frame-src`, so a new one is a change to `EmbedProviders`, reviewed for
privacy.

## Consequences

- Reading a site, its search and its contact pages sets no cookie. The sign-in, registration and code pages still do,
  because they are the start of something that needs one.
- Public forms of modules use the session's token, as before, until the module contract has a way to ask for a signed
  one.
- A form left open for over 25 hours answers "This form has expired", and so does every open contact form when
  `APP_SECRET` changes.
- The theme check reads source, so an address put together while a page is made isn't seen. The policy blocks it.
