# No third parties, no cookies (GD-6)

**What:** someone who only reads the site gets no cookie and their browser contacts nobody else: not for fonts, scripts,
images or statistics. That includes search and pages with a contact form. No cookie banner is needed, so there is none.

**When there is a cookie** (always strictly necessary):

- signing in, registering, resetting a password or accepting an invitation;
- after sending a contact form, only until the page has shown the result.

**The contact form** works without JavaScript and without a cookie. It can only be sent from the site itself. Left open
for more than 25 hours, it says "This form has expired": reload the page and send it again.

**Who else a page may contact:** the site's CDN, if the operator set one, for files; and YouTube, Vimeo or OpenStreetMap,
only after the reader presses *Show the video* or *Show the map*.

**Themes** that load anything from another server (Google Fonts, for example) are refused, with the file and the line to
change. See `theme-validation.md`.

## For developers

- ADR-0082 has the click-to-load pattern to follow for anything from another service; the `embed` block is the reference.
- `SightPress\Module\Privacy\ConsentManager` is in the site's container. Until a later version, `allows()` and
  `hasConsented()` always answer false: check `allows()` before setting a cookie that isn't strictly necessary.
  `record()` throws.
- A form of your module gets its token from `csrf_fields()`, which starts a session and so sets a cookie. Only core's
  contact form has the signed token.
- Contact form templates of your own use `{{ f.start(form, action, form_token: form_token) }}`.

## To document

- How-to: "Privacy for visitors: what your site does and doesn't do" (GD-8), with how to check it in the browser's tools.
- Reference: the cookies, and the theme rules with their messages.

## Code and tests

- `src/Http/Csrf/FormTokens.php`, `CsrfMiddleware`, `src/Theme/ThemeRemoteAssets.php`, `src/Infrastructure/Privacy/SiteConsent.php`
- `tests/Integration/Privacy/NoThirdPartiesTest.php`, `tests/Unit/Theme/ThemeRemoteAssetsTest.php`, `tests/A11y/blocks-m4.spec.ts`
