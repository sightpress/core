# Area 3 — Authorisation

- Reviewed: 2026-12-09, H-1.2, core `main` after 0.6.0 (8889268), against [ADR-0094](../../adr/0094-threat-model-and-security-review-map.md) area 3.

## What was checked

- **Every route and every console command**, in `tests/Integration/Security/RoutePermissionTableTest.php` (see below).
- `RoutePermissionMiddleware` (route `permission`, ADR-0062) and `AdminAccessMiddleware`: a signed-out visitor is
  sent to sign in, someone without `admin.access` under `/admin` gets 403.
- `VoterAuthorizer`: with no subject it uses the actor's permissions; with a subject the first voter that supports it
  decides; otherwise it refuses.
- `PageVoter`: edit needs `page.edit.any` (any state) or `page.edit.own` (one's own draft); submit, reject, approve,
  publish, unpublish, archive, trash and purge each need their permission and the right state; members never see an
  unpublished page.
- Handlers that act on an id from the request load the thing and check it, not only the route: `PageEditorHandler`,
  `PageDocumentHandler`, `PageTranslationHandler`, `PageRevisionsHandler`/`PageRevisionHandler` (versions looked up
  within the page), `PagePurgeHandler`, `PageScheduleHandler`, `PageOperationsHandler` (moving needs `page.edit.any`,
  copying needs View and `page.create`); a forbidden POST is 403 and a GET falls back to a read-only view.
- `PageWorkflow::apply()` checks each transition; `PageSchedule` re-reads the scheduler's permissions when it runs.
- The page editors (`DocumentAssembler`, `BlockDocument`): locked blocks and refs resolve only against the opened
  page's saved blocks.
- `PageRows` and `PageListHandler` (admin at scale): `PageRows::visible()` matches `PageVoter` in SQL, filters and
  paging are bound parameters, ancestors one can't open are shown without their title; `NewPageHandler` offers only
  parents one may view.
- `RoleGrantPolicy` (nobody changes their own role; `user.invite` gives only `contributor`), `RoleAdministration` and
  `RoleManager` (Admin and Member fixed, only permissions of modules that are on, the sign-up guard in both,
  `stillManages()`), `RoleRepository` clears the permission cache on every change; `CorePermissions` (the sign-up-safe
  set matches ADR-0014); `TenantPolicies` on invite, acceptance, sign-up and email change.
- `UserDataTarget`, `DeleteUserHandler`, `Erasures::guard()`, `DataExports::download()`; `TusUploadHandler` and
  `DirectUploadHandler` find sessions by id **and** owner; `MenuItemHandler`; the Features handlers (`module.manage`,
  locked and needed-by checks); dashboard widgets (each widget's `permission()`).
- `ModuleGate`: every route of an optional module is wrapped in `SiteScopedHandler`/`SiteScopedMiddleware` and
  answers 404 when the module is off for the site. `MembersOnlyMiddleware`: the open list is exact paths or reserved
  root slugs (`Slug::RESERVED`).
- The assistant: `TranslationDraftService` and `PageTextQuery::forEditing()` need Edit; `AssistantInsertHandler`
  stores only to the person's own session and returns only under `/admin`.
- Console commands are not reachable over HTTP: `Kernel::console()` is called only from `bin/sightpress` and
  `PreviewSite`; the skeleton's web server sends only `/index.php` to PHP.

## The route-permission table

`RoutePermissionTableTest` lists every route of core's modules and of an installed module (the `acme/events`
fixture) by name, with what guards it: public (and why), the signed-in person's own account, or an admin screen with
the permissions it needs (any one of them; `a+b` needs both). Every console command is listed with why it needs no
permission (operator-only, ADR-0094). A new route or command fails the test until it is added. The table is checked
against the running kernel:

- every route and command exists in the table, and nothing in the table is gone;
- a route's own `permission` matches; every route under `/admin` needs `admin.access`, and no other route does;
- signed-out visitors are sent to sign in from every guarded route (an export answers 404, so its existence isn't
  given away);
- members are refused every admin route;
- someone with only `admin.access` is refused every screen that needs more, and let through the rest;
- someone with **each** listed permission (every alternative, not only the first) gets through.

Checking every alternative corrected three rows of the first draft of the table (`people.users` needs
`user.manage`; the privacy screens for one person accept `user.manage` as well as `privacy.manage`).

## What was found

- Three findings in released code, reported privately; described here once the fixed release is out.
- One hardening note (a module route of a module that is off answers 303/403 before 404) went with the private report.

## Tests added

- `tests/Integration/Security/RoutePermissionTableTest.php` (6 tests).
