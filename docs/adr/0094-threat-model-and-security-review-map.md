# 0094 — Threat model and the security review map

- Status: Proposed
- Date: 2026-12-06

## Context

`0.7.0` checks SightPress for security area by area (H-1), and keeps it checked: dependency and taint checks in CI
(H-1.1), a review of the whole codebase one area at a time (H-1.2), fuzz and brute-force tests that keep running
(H-1.3 … H-1.8) and a review of the page cache (H-1.9). A review "of everything" has no end point, so this ADR says
what we protect, from whom, where the boundaries are and, for each area, where an attacker comes in and which
controls are already there. The ordered area list at the end is the map the H-1.2 reviews work through; each area is
closed by a review note that lists what was checked, what was found and the tests added.

Controls below are named by the class that implements them, so a reviewer can start from the code. Points marked
**To check** are questions for the review, not findings: nothing here has been confirmed as a vulnerability.

## Decision

### Scope

- **In scope:** core, `module-interface`, `theme-interface`, the core modules, `theme-default`, the module and
  theme templates, and the skeleton, including its Docker images and nginx config (people copy them as they are).
- **Out of scope:** the operator's own server, TLS set-up, DNS and cloud accounts (the security docs of H-1.10 say
  what the operator must do), and third-party modules and themes beyond the contract boundary: we check what core
  lets a module or theme do, not what one does with it.
- **External penetration test:** decided 2026-12-15: one small external test of a skeleton deployed with the
  `0.8.0` production Docker Compose profile, against the `0.9.0` release candidate, scoped by the published test
  scope page (H-1.10). It is booked before `0.9.0` is tagged; its findings are fixed, or listed with a reason, before
  `1.0.0`.
- **Taint analysis (H-1.1):** Psalm's taint analysis only (no type checking, PHPStan stays the type checker) if it
  parses the codebase on PHP 8.5; otherwise PHPStan rules for the same sinks in `tests/PHPStan`. CodeQL covers the
  admin and theme JavaScript and the workflows only (it has no PHP support).

### Assets

| Asset | What it is | Worst outcome |
|---|---|---|
| Accounts | people, their roles, password hashes, phone numbers, two-step settings | take-over of an admin; signing in as someone else |
| Sessions | session records in files, the database or Redis (ADR-0081), remember-me tokens | session theft or fixation; staying signed in after sign-out everywhere |
| Personal data | contact messages, consent records, SMS log, analytics, audit log, export ZIPs, erasure log | disclosure to another person or site; data kept after erasure |
| Tenant isolation | one tenant, many sites, each with its own database, storage and container (ADR-0003) | one site's data or admin reached from another site's host |
| Content | pages, revisions, drafts, scheduled and members-only pages, media | a draft or members-only page shown to the public; stored XSS for every visitor |
| Files | media, captions, transcripts, theme assets, branding (logo, icons) | a script served from the site's origin; reading files outside the site's storage |
| Keys and secrets | `APP_SECRET`, `PRIVACY_ERASURE_KEY`, encrypted DSNs and API keys, SMS and AI provider keys, storage keys | forging signed URLs, codes, form tokens; using the site's paid providers |

### Actors

| Actor | Can reach | Trusted with |
|---|---|---|
| Anonymous visitor | public pages, search, contact form, sign-in and sign-up pages, signed media URLs, `/_sms/webhook` | nothing |
| Contributor | admin with own drafts and media | content they write, never published without review |
| Editor | admin pages, media, menus, publishing | site content |
| Site admin | settings, people and roles, modules, themes, privacy tools, API keys | one site, through the admin only |
| Operator with CLI | `bin/sightpress`, `config/tenant.php`, `config/sites.php`, `.env`, the server | the whole tenant |
| Module author | code that runs in the site container through `module-interface` | only what the contract gives (routes, blocks, migrations, listeners) |
| Theme author | Twig layouts, assets and tokens through `theme-interface` | layouts and assets; no PHP |
| AI provider | assistant prompts and answers | text it is sent; its answers are untrusted input |
| SMS provider | numbers and code texts; webhooks back to the site | numbers it is sent; its webhooks are untrusted until signed |

### Trust boundaries

1. **Tenant ↔ site:** the tenant loads modules, themes and config; each request is bound to one site by its host
   (`SiteResolverMiddleware`), and every site service comes from that site's container (`SiteContainerFactory`).
2. **Site ↔ site on one tenant:** separate databases, storage roots (`SiteFilesystems`) and session stores; signed
   values carry the site in their HMAC (`MediaUrlSigner`, `FormTokens`).
3. **Core ↔ module:** modules use only `module-interface`; routes go through `RouteInstaller`, `ModuleGate` and
   `RoutePermissionMiddleware`; a broken module is skipped (`UnavailableModuleLog`); PHPStan's module boundary rule
   keeps core modules on the same contract.
4. **Core ↔ theme:** themes are validated (`ThemeValidator`, `ThemeChecker`), assets are served by
   `ThemeAssetHandler` with a strict policy for SVG, and core passes already-escaped HTML to layouts.
5. **App ↔ storage/CDN:** files leave the app through signed URLs (`MediaUrlSigner`, `DeliveryMediaUrlGenerator`)
   or direct-to-bucket uploads (`DirectUploads`, `BucketUploads`).
6. **App ↔ outbound processors:** every outbound request goes through `OutboundHttp` with `OutboundHosts`
   (ADR-0075); the assistant adds `EndpointGuard` (ADR-0040); SMS goes through `SmsHttp` and `TwilioProvider`.

### The review map (H-1.2 order)

#### 1. Tenant resolution and isolation

- **Entry points:** the `Host` header on every request; `config/sites.php` (`SiteRegistryFile`, `FileSiteRepository`);
  CLI commands that take a `<site>` argument (`SiteRepository::find()`); `config/tenant.php` (`TenantConfigLoader`).
- **Attacker wants:** another site's pages, admin, sessions or files from a host they control or share; a cache
  key or a link built from a forged host; a CLI command run against the wrong site.
- **Controls:** `SiteResolverMiddleware` (unknown host → 404, disabled → 503, archived → 410);
  `SiteContainerFactory` and `SiteContainer` (one container, connection and dispatcher per site); `SiteFilesystems`;
  `SessionStores` (store per site); `NoSiteConfiguredMiddleware`; `TenantPolicies` (domain policy on create and
  change); `DomainName`.
- **To check:** client IP comes from `REMOTE_ADDR` everywhere (`RateLimitMiddleware`, `SignIn`, `PasswordReset`,
  `AnalyticsRecorder`, `ContactFormHandler`, …) and there are no trusted proxies yet, so behind a load balancer every
  visitor shares one rate-limit key (H-1.4); the skeleton's nginx is a catch-all (`server_name _`), so the
  app is the only host check; a site's container or cached `Site` reused after a domain change in a long-running
  worker.

#### 2. Sign-in, sessions and accounts

- **Entry points:** `LoginHandler`, `LogoutHandler`, `RegisterHandler`, `RegisterCodeHandler`,
  `ForgotPasswordHandler`, `ResetCodeHandler`, `ChoosePasswordHandler`, `SetupAccountHandler`, `ChangeEmailHandler`
  and `ChangePhoneHandler` with their code handlers, `AcceptInvitationHandler`, `InvitationCodeHandler`, step-up
  (`ConfirmHandler`, `ContinueHandler`, `SecuritySettingsHandler`), phone sign-in, domain registration
  (`TenantDomainRegistration`).
- **Attacker wants:** account take-over by guessing, code brute force, session fixation or theft; account
  enumeration; a stronger role through sign-up or an invitation; free SMS sent to numbers they choose.
- **Controls:** `SignIn`, `SessionAuthenticator`, `PasswordHasher`, `PasswordPolicy`, `PasswordRules`; `EvenTiming`
  (no enumeration by timing); `VerificationCodeStore` (HMAC'd codes and addresses) and `CodeSession`;
  `RememberTokens` (selector + hashed validator, rotated, revoked on password change); `SessionMiddleware`
  (`__Host-` cookie, `HttpOnly`, `SameSite=Lax`, `Secure`, regenerated on sign-in), `DatabaseSessionStore`,
  `FileSessionStore`, `RedisSessionStore`, `ExpiringSessionStore`, `PersonSessions`; `RateLimiters` (`sign_in`,
  `verification_*`, `registration`, `sms_*`); `StepUpGate`, `StepUpMiddleware`, `CriticalActions`, `TwoStep`;
  `RoleSafety` and `RegistrationRole` (sign-up roles, ADR-0014); `ReturnTarget` (same-site return only);
  `CsrfMiddleware` (`CsrfTokens`, `Sec-Fetch-Site`, `Origin`).
- **To check:** the rate-limit key falls back to a fixed string when `APP_SECRET` is missing (`RateLimiters`);
  limits are per host until H-1.4; sign-out everywhere after a password change covers every session store;
  `ReturnTarget` with encoded, protocol-relative and backslash paths.

#### 3. Authorisation

- **Entry points:** every admin route and module route; every CLI command; `Authorizer::can()` calls in handlers.
- **Attacker wants:** an action their role doesn't allow (publish as a contributor, change roles as an editor, read
  another person's data), or an admin screen with no permission at all.
- **Controls:** `RoutePermissionMiddleware` (route `permission`, ADR-0062), `AdminAccessMiddleware` (`admin.access`),
  `VoterAuthorizer` (refuses by default) with `PageVoter`, `GrantedPermissions`, `PermissionCatalogue`,
  `CorePermissions`, `RoleManager`, `RoleGrantPolicy`, `RoleAdministration`; `ModuleGate` (routes of a module that
  is off answer 404); `TenantPolicies` (X-5); `MembersOnlyMiddleware`; `RoutePermissionTableTest` (every route and
  command with what guards it, checked against the running kernel; added by H-1.2).
- **To check:** the route table test (every route has a permission or is public on purpose) lands first in H-1.2;
  handlers that act on an id from the request check the subject, not only the route permission; CLI commands are
  operator-only by design and say so.

#### 4. Content

- **Entry points:** the page editor (`PageEditor`, `Page/Admin/Editor`), the three page editors (codecs, refs, locked blocks) once
  they land, every block type's `render()` / `renderMarkdown()` (`Block/Type`), placeholders (`Placeholders`,
  `RichTextPlaceholders`), embeds (`EmbedBlock`, `EmbedProviders`), redirects (`PageRedirects`), revisions
  (`RevisionHistory`, `RevisionDiff`), scheduled publishing, previews, `PublicPageHandler`, `PageMarkdown`.
- **Attacker wants:** stored XSS for visitors or admins; a draft, preview or members-only page shown to the public;
  an open redirect from the site's own domain; another person's details through a placeholder.
- **Controls:** `RichTextSanitizer` and `StyleSanitizer` (`symfony/html-sanitizer`), `DefaultBlockValidator` and
  block schemas, `DefaultBlockRenderer`, `Html`; Twig auto-escaping; `PublicPageHandler` (only pages the visitor may
  view, everything else 404); `PageWorkflow` and `PublishBlocked`; placeholders filled after cleaning, personal
  values only for members-only HTML (ADR-0089); embeds load nothing until asked; `SecurityHeadersMiddleware`
  (nonce CSP); the page editors save through `DocumentAssembler` and `PageSaving`, so what a codec reads goes
  through the same block checks as the block view, and their preview validates first (added by H-1.2).
- **To check:** each `|raw` in core's templates (editor preview, public page `content`/`hero`/`aside`, SEO head,
  dashboard widgets, charts, policy review) is fed only by sanitised or built HTML; redirects can't point off-site
  unless meant to; previews and revision diffs need the right permission. The page editors are reviewed here after
  PE-3.

#### 5. Media and uploads

- **Entry points:** classic upload (`MediaUploader`), tus (`ChunkedUploads`, `UploadSessions`), direct-to-cloud
  (`DirectUploads`, `BucketUploads`, `DirectUploadAfterResponse`), `MediaFileHandler` (range requests), signed URLs,
  captions and transcripts, branding files (`BrandingFileHandler`), media import (`SiteMediaImportCommand`).
- **Attacker wants:** a script or HTML served from the site's origin; files outside the upload folder (path
  traversal); filling the disk or the bucket; reading an unpublished file; a signed URL reused for another file,
  size or site.
- **Controls:** `MediaTypes` (content-sniffed allow-list, no SVG), `UploadAllowance`, `UploadRefusals`,
  `MediaLimits`, `SiteMediaLimits`, `TenantMediaLimits`, `UploadLimits`, `RequestOverflowMiddleware`; `FileName`;
  `ImageProcessor` (re-encodes images); `WebVtt`; `SvgCleaner` (logos only) and strict CSP on SVG; `MediaAccess`;
  `MediaUrlSigner` (HMAC over site, key, width and expiry); `UploadCleanupJob`; `RateLimiters` (`upload_part`).
- **To check:** tus offsets and sizes (negative, overlapping, past the limit); what direct-to-cloud accepts before
  the server checks the object; `ByteRange` edge cases; `Content-Disposition` and `Content-Type` on every file
  response. Fuzzing is H-1.3.

#### 6. Themes and modules

- **Entry points:** module discovery (`ComposerModuleDiscovery`, `ModuleLoader`, `ModuleCatalogue`), module routes,
  migrations, listeners and services (`Module/Registrar`), theme loading (`ThemeLoader`, `ThemeRegistry`), theme
  assets (`ThemeAssetHandler`, `PublishedAssets`), theme preview (`PreviewTheme`), switching modules
  (`SiteModuleCommand`, admin) and themes (`AppearanceHandler`).
- **Attacker wants:** a module route that skips core's checks; a module reaching another site's services; a theme
  asset path that reads outside the theme; theme Twig that turns escaped text into markup.
- **Controls:** `RouteInstaller`, `ModuleGate`, `RoutePermissionMiddleware`, `ModuleScopedContainer`,
  `ModuleScopedRegistrar`, `ModulePolicy`, `SiteModuleStore`, `UnavailableModule`; `ThemeValidator`, `ThemeChecker`,
  `ThemeRemoteAssets` (no remote assets); `ThemeAssetHandler` (versioned, strict CSP for SVG).
- **To check:** theme asset path normalisation; module routes without a permission are public on purpose; a
  module's migration runs only against its site.

#### 7. Assistant, SMS, search, analytics, contact form and mail

- **Entry points:** assistant tasks (`Assistant/Task`, `AssistantHttp`), the SMS webhook (`SmsWebhookHandler`) and
  outbox (`SmsOutbox`, `SmsSender`), search (`SearchHandler`, `SiteSearch`), analytics recording
  (`AnalyticsRecorder`, `SearchListener`), the contact form (`ContactFormHandler`, `ContactForm`), every email
  (`MailSender`, `TransportMailSender`, `ContactMailer`, `RegistrationMailer`, `InvitationMailer`).
- **Attacker wants:** prompt injection that leaks data or writes markup; SSRF through a provider URL; free SMS or a
  spoofed delivery receipt; a slow or crashing search query; personal data in analytics; mail header injection or
  using the contact form as a spam relay.
- **Controls:** `EndpointGuard`, `HostResolver`, `OutboundHttp`, `OutboundHosts`; `AssistantBudget`, `InputSchema`,
  `JsonAnswer`, `PlainText`; `SmsWebhookHandler` (signature, replay), `SmsOptOuts`, `SmsBudgetStatus`,
  `SmsNumberHash`, `PhoneNumbers`; `RateLimiters` (`search`, `contact_form`, `assistant`, `sms_*`);
  `QueryRedactor`, `BotClassifier`; `FormTokens` (stateless contact form token), `ContactMailer` (the visitor is
  only reply-to); `symfony/mime` headers.
- **To check:** every assistant answer is treated as text unless it goes through the sanitiser (H-1.7); the guard
  with IP encodings, IPv6 and redirects (H-1.6); the headers analytics reads (H-1.5).

#### 8. Privacy tooling

- **Entry points:** *Download your data* (`DataExports`, `ExportBuilder`, `ExportJob`, `DownloadHandler`),
  `data.html`, erasure (`Erasures`, `PersonEraser`, `ErasureJob`, `CancelErasure`, `DeleteAccountHandler`,
  `DeleteUserHandler`), `ErasureLog` and `ReapplyErasures`, consent records (`ConsentRecords`, `YourConsents`),
  `UserDataHandler`, the generated policy (`PolicyHandler`, `PolicyReview`).
- **Attacker wants:** another person's export; markup that runs when `data.html` is opened; an erasure that leaves
  data behind, or an erasure of someone else; the erasure log turned back into who was erased.
- **Controls:** `ExportBuilder` (own data only), `ZipWriter`, `ErasureKey` (keyed hashes with a key id),
  `ErasureRefused`, `SignedInDevices`, `BatchedDelete`, `InventoryCheck`, `PrivacyExtensions`; step-up on account
  deletion (`CriticalActions`).
- **To check:** ZIP entry names; escaping in `data.html`; the download link's lifetime and owner check; the policy
  review's `|raw`.

#### 9. Operator surface

- **Entry points:** `config/tenant.php` (`TenantConfigLoader`, `TenantConfig`), `.env` (`APP_SECRET`, `APP_DEBUG`,
  `APP_ENV`, provider keys), `config/sites.php`, `system:check` (`SystemCheckCommand`), error pages
  (`ErrorHandlingMiddleware`, `ErrorResponder`, `HtmlErrorRenderer`, `JsonErrorRenderer`), logs (`LoggerFactory`),
  the skeleton's `docker/php/Dockerfile`, `docker/php/entrypoint.sh` and `docker/nginx/*.conf*`.
- **Attacker wants:** stack traces or secrets on an error page in production; a weak or missing `APP_SECRET`; files
  in `var/` or `config/` served by the web server; personal data in logs.
- **Controls:** `TenantConfigException` validation at boot (including `APP_DEBUG`); `SecretBox` (encrypted DSNs and
  keys); `ErrorResponder` (details only in debug mode); `SecurityHeadersMiddleware`; `SessionStoreCheck`,
  `ServerLimitsCheck`, `DirectUploadCheck`, `PolicyReport`; the skeleton's nginx sends only `/index.php` to PHP and
  sets `expose_php=Off`.
- **To check:** what happens with no or a short `APP_SECRET` in production; personal data in every error path
  (H-1.8); which user the PHP image runs as; nginx headers on static files.

### What each review leaves behind

- A review note per area in the PR (or private advisory) that closes it: what was checked, what was found, the tests
  added.
- A finding is fixed with a test that fails before the fix, and filed as a private security advisory until the fixed
  release is out. A finding in a released version gets a `0.6.x` patch release; one in new code is fixed before
  `0.7.0`.
- New controls found or added during the reviews are added to this ADR's area list.

## Consequences

- H-1.2 has a fixed list and a fixed order; H-1.3 … H-1.9 each name the area they test.
- The H-1.10 security docs are written from this ADR, without the "To check" points or exploit detail.
- Trusted proxies and the shared rate-limit store (H-1.4) are known weaknesses until they land; the security
  docs say so for `0.7.0` if they don't.
