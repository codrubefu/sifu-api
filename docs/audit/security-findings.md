# Security Findings — Sifu (sifu-api + sifu-ui)

Audit date: 2026-11-30 · Branch audited: `claude/tender-cerf-gzjdjn`
(`sifu-api` @ `368ae8b`, `sifu-ui` @ `90f1c55`) · Mode: read-only.

Classification used in this document:

- **Confirmed** — reproduced with a probe test, or proven by code path with no
  mitigating control found.
- **Potential** — a risk or weakness whose exploitability depends on deployment,
  configuration or a further condition that could not be verified.

Severity scale: Critical / High / Medium / Low / Informational.
Effort scale: XS (< 2 h) · S (≤ 1 day) · M (2–4 days) · L (1–2 weeks).

How probes were run: the repositories were exported (`git archive`) into a scratch
directory outside the working trees, dependencies were installed **only in that
scratch copy**, and throw-away PHPUnit probe tests were executed against the
in-memory SQLite test database. No file in either repository was modified by the
probes, and no shared or production system was contacted.

---

## Summary table

| ID | Title | Severity | Status | Component |
|---|---|---|---|---|
| SEC-001 | Cross-tenant read/write/delete through route-model binding (tenant scope inactive) | **Critical** | Confirmed (probe) | API — authorization |
| SEC-002 | Known-vulnerable framework and library versions | **High** | Confirmed (`composer audit`, `npm audit`) | API + UI dependencies |
| SEC-003 | Unauthenticated account lockout through the shared login/reset limiter | Medium | Confirmed (probe) | API — authentication |
| SEC-004 | Member search bypasses location and instructor scoping | Medium | Confirmed (code) | API — users |
| SEC-005 | GDPR erasure can target higher-privileged users | Medium | Confirmed (code) | API — GDPR |
| SEC-006 | Own e-mail change without re-authentication (two bypass paths) | Medium | Confirmed (code) | API — users / GDPR |
| SEC-007 | Bearer token and full profile in `localStorage`, 7-day lifetime, no CSP in repo | Medium | Potential | UI + integration |
| SEC-008 | Per-account login cap split by alternative `organization_id` spellings | Low | Confirmed (probe) | API — authentication |
| SEC-009 | SMTP SSRF guard gaps (unresolvable hosts, CGNAT/NAT64/6to4, rebinding) | Low | Confirmed (code + PHP check) | API — SMTP settings |
| SEC-010 | Personal-data exports and tokens are never purged | Low | Confirmed (code) | API — GDPR / data retention |
| SEC-011 | `push_token` exposed to staff; push device registration can be taken over | Low | Confirmed (code) | API — notifications |
| SEC-012 | Upload hardening: antivirus fail-open, client-supplied extension | Low | Confirmed (code) | API — documents |
| SEC-013 | Password policy weaker than documented (`*_UNCOMPROMISED_THRESHOLD` not implemented) | Low | Confirmed (code vs docs) | API — authentication |
| SEC-014 | Custom-field values can be written for arbitrary entity IDs/types | Low | Confirmed (code) | API — custom fields |
| SEC-015 | Risky defaults in `.env.example` and Docker entrypoint | Low | Potential | API — configuration |
| SEC-016 | Docker Nginx reflects any `Origin` with credentials | Low | Potential | API — deployment |
| SEC-017 | Payment callback has no replay window; one secret for all tenants | Low | Potential | API — payments |
| SEC-018 | Post-login redirect relies on a vulnerable React Router version | Low | Potential | UI |
| SEC-019 | Peer administrators can reset each other's password/e-mail | Informational | Potential (design) | API — users |
| SEC-020 | CORS `supports_credentials=true` unnecessary; typo in default origin list | Informational | Confirmed (config) | API — CORS |

---

## SEC-001 — Cross-tenant read/write/delete through route-model binding

- **Severity:** Critical · **Status:** Confirmed by probe · **Effort:** S (fix) + M (regression tests)
- **Affected component:** API authorization layer, every route that binds a tenant model
  and relies only on the global scope.
- **Files:**
  - `bootstrap/app.php:20-32` — `auth.bearer` registered as a plain alias; no middleware priority.
  - `app/Users/Http/Middleware/AuthenticateBearerToken.php:18-37` — sets `Auth::setUser()` only when the route middleware runs.
  - `app/Users/Models/Concerns/BelongsToAuthenticatedOrganization.php:19-36` — the tenant global scope returns early when `Auth::user()` is null.
  - Controllers without an explicit ownership check, e.g.
    `app/Users/Http/Controllers/Api/GroupController.php:66,71,88`,
    `LocationController.php:60,65,82`, `LocationGroupController.php:44,51,60`,
    `GradeController.php:56,61,68,75,101,122`,
    `app/Service/Http/Controllers/Api/ServiceController.php:73,78,97,120`,
    `app/Events/Http/Controllers/Api/TrainingGroupController.php:80,94,110,134,166`,
    `EventCategoryController.php:74,88,103`, `EventOccurrenceController.php:123`,
    `app/Articles/Http/Controllers/Api/ArticleController.php:111,116,139`,
    `app/CustomFields/Http/Controllers/Api/CustomFieldController.php:51,56,68`.

**Description.** In Laravel 11+ the `api` middleware group contains
`SubstituteBindings`. Route-level middleware (`auth.bearer`) runs after the group
middleware unless it is placed in the middleware priority list (for example by
implementing `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests`). As a
result, implicit route-model binding executes **before** the user is
authenticated. The organization global scope reads `Auth::user()`, finds nothing,
and adds no constraint. The model of any organization is resolved, and the
controller operates on it.

Controllers that perform an explicit check (`EventController`, `PaymentController`,
`CampaignController`, `EmailTemplateController`, `UserController::abortIfUserIsNotVisible`,
`UserDocumentController`, `OccurrenceAttendanceController`, `ServiceUser::resolveRouteBinding`)
are not affected. Their presence suggests the binding order was noticed locally
but not fixed at the root.

**Evidence (probe, fresh auth guard per request, as in production PHP-FPM):**

| Request (as admin of organization A, target owned by organization B) | Result |
|---|---|
| `GET /api/groups/{B}` · `GET /api/locations/{B}` · `GET /api/services/{B}` | 200 with B's data |
| `GET /api/training-groups/{B}` · `GET /api/event-occurrences/{B}` · `GET /api/articles/{B}` · `GET /api/custom-fields/{B}` | 200 with B's data |
| `PATCH` locations, location groups, grades, services, training groups, event categories, groups, articles, custom fields | 200; value persisted in B's row |
| `DELETE /api/locations/{B}` | 204; row deleted |
| `DELETE /api/grades/{B}` | 204 (soft delete) |

**Why the test suite does not catch it.** Feature tests reuse one application
instance per test. `Auth::setUser()` from an earlier request in the same test stays
on the guard, so later requests are scoped. For example,
`tests/Feature/Events/TrainingGroupTest.php:75-89` calls the list endpoint first and
then asserts 404 on the foreign record; the probe calling the same endpoint with a
fresh guard returns 200.

**Exploitation scenario.** Any authenticated user holding a common right
(`groups.manage`, `locations.manage`, `services.manage`, `articles.manage`…) in any
organization iterates numeric IDs: reads other clubs' price lists, groups, articles
and schedules; renames or deletes their locations; changes service prices; edits
group labels. With `groups.manage` the attacker can also add rights they hold to a
foreign group (`PrivilegeGuard` only checks that the actor holds those rights).

**Business impact.** Breaks the core multi-tenant promise. Integrity and
availability loss for other customers, confidentiality loss of commercial data,
contractual and GDPR exposure (Art. 32), reputational damage.

**Recommended solution.**
1. Authenticate before binding. Preferred: make `AuthenticateBearerToken` implement
   `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests` (it is already in the
   default priority list ahead of `SubstituteBindings`), or add
   `$middleware->prependToPriorityList(SubstituteBindings::class, AuthenticateBearerToken::class)`
   in `bootstrap/app.php`. A custom guard (`Auth::viaRequest`) used through `auth:bearer`
   is an alternative.
2. Defence in depth: add a reusable ownership check (policy or trait) so a binding
   that bypasses the scope still yields 404.
3. Regression tests: a base helper that calls `Auth::forgetGuards()` before each
   request, and a data-driven test that walks every route with a bound tenant model
   and asserts 404 for a foreign record.
4. Review audit logs for `PATCH`/`DELETE` where `actor.organization_id` differs from
   the record's `organization_id`.

---

## SEC-002 — Known-vulnerable framework and library versions

- **Severity:** High · **Status:** Confirmed (versions) / exploitability per advisory not verified · **Effort:** S–M
- **Files:** `composer.lock` (`laravel/framework` v13.7.0, `symfony/*` 7.4.11-era, `guzzlehttp/guzzle`, `guzzlehttp/psr7`, `league/commonmark`, `symfony/yaml`); `sifu-ui/package-lock.json` (`vite` 8.2.2, `react-router` 6.30.x, `i18next`, transitive `brace-expansion`, `source-map-js`, `zod`, `minimatch`).

**Description.** `composer audit --locked` reports 56 advisories (1 critical,
~16 high). `npm audit --package-lock-only` reports 14 (4 high, 10 moderate).
Advisories relevant to this code base:

| Package | Advisory | Relevance |
|---|---|---|
| laravel/framework < 13.12 | Temporary signed URL path confusion | The app issues temporary signed URLs (`UserDocumentController:95-106`, `GdprController:61-66`). Bearer auth and org checks still apply, which limits impact. |
| laravel/framework ≤ 13.9 / < 13.10 | CRLF injection in the default `email` rule | `email` rule used on user, login and reset input; addresses reach mail headers. |
| symfony/mime (CVE-2026-45067, CVE-2026-45070) | E-mail header / SMTP command injection | Same mail path (account mail, campaigns). |
| symfony/http-foundation (CVE-2026-108082) | ReDoS in `HeaderUtils::split()` via `Cache-Control` | Potentially reachable by unauthenticated requests. |
| guzzlehttp/guzzle / psr7 | Host-check bypass, CRLF in request line | Used by `Http::` (SMS, push). Inputs are configuration, so impact is low. |
| laravel/framework (CVE-2026-114509, critical) | TokenGuard bypass | **Not applicable**: `config/auth.php` defines only the `session` guard; custom bearer middleware is used. |
| vite 8.2.0–8.2.2 | Dev-server file disclosure / cross-origin script | Development only (`vite.config.ts` binds `0.0.0.0`). |
| react-router 6.x | Open redirect via backslash in `useNavigate` | See SEC-018. |

**Exploitation scenario.** For example, a header-injection payload passing the
outdated `email` rule could add `Bcc:` recipients to account mails; a crafted
`Cache-Control` header could tie up PHP workers on shared hosting.

**Business impact.** Exposure to publicly documented attacks; audit/compliance
findings for outdated components (OWASP A06).

**Recommended solution.** `composer update laravel/framework symfony/* guzzlehttp/* league/commonmark --with-dependencies`
within existing constraints, then full test run; `npm update vite react-router-dom i18next typescript-eslint`.
Add `composer audit` and `npm audit --omit=dev --audit-level=high` to CI, and
Dependabot/Renovate. (Not done in this audit, by rule.)

---

## SEC-003 — Unauthenticated account lockout through the shared limiter

- **Severity:** Medium · **Status:** Confirmed by probe · **Effort:** S
- **Files:** `app/Users/Providers/AppServiceProvider.php:55-61`; `routes/user.php:19-21`.

**Description.** The `login` limiter includes a per-account bucket
(`account|organization_id|email`, 20/hour) that does not depend on the IP. The
same limiter is attached to `/login`, `/password/forgot` and `/password/reset`, and
the throttle middleware counts **every** request, successful or not.

**Evidence.** 20 `POST /api/password/forgot` requests for a victim's address from 20
different IPs all returned 200; the victim's subsequent correct-password login from a
new IP returned **429**.

**Exploitation scenario.** An unauthenticated attacker who knows an
administrator's e-mail and the organization ID (public via `/organizations/by-url`)
sends 20 requests per hour and keeps the account locked out of both login and
password reset indefinitely.

**Business impact.** Targeted denial of service on staff accounts (front desk,
administrators) during opening hours.

**Recommended solution.** Count only failed logins (`RateLimiter::hit()` in
`AuthController` after a failed check, `RateLimiter::clear()` on success); give
`/password/forgot` and `/password/reset` their own limiters keyed by IP + identity;
keep the per-account cap for failures only, preferably with progressive delay
instead of a hard block.

---

## SEC-004 — Member search bypasses location and instructor scoping

- **Severity:** Medium · **Status:** Confirmed (code) · **Effort:** XS
- **Files:** `app/Users/Http/Controllers/Api/UserController.php:63-77`; compare `userList()` at `:79-84` and `abortIfUserIsNotVisible()` at `:426-429`.

**Description.** `GET /api/users/search/user-code` explicitly removes
`LocationAccessScope` and does not apply `InstructorScope::members()`, unlike every
other user listing. An empty `search` returns all members of the organization,
paginated up to 100 per page, serialized with the full `UserResource` (e-mail,
phone, services, `push_token`).

**Exploitation scenario.** A location-restricted receptionist or a scoped
instructor with `users.view` enumerates every member of every location.

**Business impact.** Internal over-exposure of personal data, contrary to the
location/instructor separation the product promises.

**Recommended solution.** Apply the same scopes as `userList()` (keep
`withoutGlobalScope` only if product owners confirm that check-in search must be
global, and then return a minimal resource). Require a minimum search length.

---

## SEC-005 — GDPR erasure can target higher-privileged users

- **Severity:** Medium · **Status:** Confirmed (code) · **Effort:** XS
- **Files:** `app/Users/Http/Controllers/Api/GdprController.php:123-159` (`consent`, `requestErasure`, `process`), `:161-167` (`subject`).

**Description.** `UserController::destroy` refuses to delete a user with more rights
than the actor (`:365`). The GDPR path does not: a user with `gdpr.process` can create
an erasure request for any user of the organization
(`POST /users/{user}/privacy/erasure-requests`) and process it
(`POST /privacy/requests/{id}/process`). `process` only prevents self-erasure.
`GdprErasureService::execute` anonymizes the account irreversibly.

**Exploitation scenario.** A staff member who received `gdpr.process` for routine
requests erases the organization owner's account.

**Business impact.** Irreversible loss of an administrator account and its audit
links; possible lock-out of the organization.

**Recommended solution.** Apply `PrivilegeGuard::targetExceedsActor()` in
`requestErasure`, `consent` (administrative) and `process`; consider a
four-eyes rule (requester ≠ processor) for erasure.

---

## SEC-006 — Own e-mail change without re-authentication

- **Severity:** Medium · **Status:** Confirmed (code) · **Effort:** S
- **Files:** `app/Users/Http/Controllers/Api/UserController.php:277-331`;
  `app/Users/Http/Requests/UpdateUserRequest.php:44-53`;
  `app/Users/Http/Controllers/Api/GdprController.php:97-104`.

**Description.** `/me/privacy/rectification` requires `current_password` for e-mail
changes. The same change is possible without it through
`PATCH /users/{self}` / `/administrators/{self}` (`targetExceedsActor` returns false
for self) and through `PATCH /users/{self}/privacy/rectification` (the check runs only
when `$user` is null). This was reported in `CODE_REVIEW_FINDINGS.md` §2 and is
still present.

**Exploitation scenario.** A stolen 7-day bearer token of an administrator is used
to change the e-mail, then `/password/forgot` delivers the reset link to the
attacker. The victim receives only an `EmailChangedMail` notice.

**Business impact.** Persistent account takeover from a short-lived compromise.

**Recommended solution.** Require and verify `current_password` whenever actor ==
target and the e-mail changes, in both `UpdateUserRequest` and
`GdprController::rectify` (`$subject->is($request->user())`). Better: confirm the new
address by link before switching.

---

## SEC-007 — Token storage and session lifetime (potential)

- **Severity:** Medium · **Status:** Potential (no XSS sink found) · **Effort:** M
- **Files:** `sifu-ui/src/api/apiCore.ts:6,40-52`; `sifu-ui/src/context/AuthContext.tsx:8-25`;
  `sifu-api/config/security.php:5` (`BEARER_TOKEN_EXPIRATION_MINUTES` default 10080);
  `sifu-api/app/Users/Services/BearerTokenService.php:118-140` (no idle timeout).

**Description.** The bearer token is stored in `localStorage`; the full
`/me` payload (e-mail, phone, consents, `push_token`, services) is also persisted
under `master-erp-auth-user`. Tokens live 7 days with no inactivity expiry. The
repository contains no production hosting configuration for the SPA, so no
Content-Security-Policy is present (`Caddyfile` is development only).

**Mitigating evidence.** No `dangerouslySetInnerHTML`, `innerHTML`, `eval`, or
`window.open` was found in `src/`; React escapes output; no third-party scripts in
`index.html`.

**Exploitation scenario.** Any future XSS (dependency compromise, new rich-text
feature) exfiltrates a token valid for up to a week, plus cached personal data, from
shared front-desk computers.

**Recommended solution.** Shorten lifetime (8–12 h) and add idle expiry based on
`last_used_at`; stop persisting the user object (refetch `/me`); deploy a strict CSP
(`script-src 'self'`) at the SPA host; in the medium term move to an `HttpOnly`
cookie session (Sanctum SPA mode) if both apps share a site.

---

## SEC-008 — Per-account login cap split by `organization_id` spelling

- **Severity:** Low · **Status:** Confirmed by probe · **Effort:** XS
- **File:** `app/Users/Providers/AppServiceProvider.php:58-60`.

**Description.** The account bucket uses the raw input. `"1"` and `"+1"` both pass
the `integer` rule and resolve to the same account, but count in separate buckets
(probe: 20 attempts each before 429). Whitespace variants are normalized by
`TrimStrings`.

**Recommended solution.** Build the key from the validated, cast value
(`(int) $request->input('organization_id')`) and a normalized e-mail.

---

## SEC-009 — SMTP SSRF guard gaps

- **Severity:** Low · **Status:** Confirmed (code + PHP filter check) · **Effort:** S
- **File:** `app/Users/Support/SmtpHostGuard.php:31-64`.

**Description.** (1) A hostname that does not resolve passes (`foreach` over an
empty list returns true), so a DNS record created later is only checked at send
time, and the SMTP library resolves again afterwards (rebinding window).
(2) `FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE` accepts 100.64.0.0/10 (CGNAT, some
cloud metadata), 198.18.0.0/15, NAT64 `64:ff9b::/96` and 6to4 `2002::/16`
(verified with PHP 8.3.6). Ports are limited to 25/465/587/2525, which caps impact.

**Recommended solution.** Reject unresolvable hosts; block the listed ranges
explicitly; connect to the validated IP (pin) rather than re-resolving.

---

## SEC-010 — Personal-data exports and tokens are never purged

- **Severity:** Low · **Status:** Confirmed (code) · **Effort:** S
- **Files:** `app/Users/Jobs/GeneratePersonalDataExport.php:35` (sets `expires_at` +24 h);
  no deletion of expired `gdpr_exports`/`report_exports` files, expired
  `personal_access_tokens` or used `password_setup_tokens` exists in `routes/console.php`
  or `app/` (only `DeleteOrganisation` and the demo reset remove them).

**Description.** The download link expires after 24 h but the JSON file with the
person's complete data stays in `storage/app/private` indefinitely.

**Business impact.** Conflicts with GDPR storage limitation; increases breach impact.

**Recommended solution.** Daily scheduled job: delete expired export files and
rows; prune expired/used tokens (`Prunable`).

---

## SEC-011 — `push_token` exposure and push-device takeover

- **Severity:** Low · **Status:** Confirmed (code) · **Effort:** XS
- **Files:** `app/Users/Http/Resources/UserResource.php:31`;
  `app/Notifications/Http/Controllers/Api/NotificationPreferenceController.php` (`registerDevice`, `updateOrCreate` keyed on `token_hash`).

**Description.** Every holder of `users.view` receives each member's `push_token`.
`POST /push-devices` re-assigns an existing token to the caller, so a known token can
be moved to another account (victim stops receiving pushes; caller receives them if
the provider routes by registration).

**Recommended solution.** Remove `push_token` from `UserResource`; refuse to
re-assign a token owned by another user.

---

## SEC-012 — Upload hardening

- **Severity:** Low · **Status:** Confirmed (code) · **Effort:** XS
- **Files:** `app/Users/Services/AntivirusScanner.php:15-17`;
  `app/Users/Http/Controllers/Api/UserDocumentController.php:142-152`.

**Description.** Scanning is skipped silently when no binary is configured
(fail-open). The stored extension comes from the client name; `mimes` validates the
content type, so `x.php` with PDF content is stored as `<uuid>.php`. Files are on the
private disk and served as attachments, so this is not directly exploitable.

**Recommended solution.** Use `$file->extension()` (guessed) or add the
`extensions:` rule; in production, refuse uploads or alert when the scanner is
missing.

---

## SEC-013 — Password policy weaker than documented

- **Severity:** Low · **Status:** Confirmed (code vs documentation) · **Effort:** XS
- **Files:** `config/security.php:17-32`; `app/Users/Support/PasswordPolicy.php`;
  `docs/deployment-security.md` ("non-zero `*_UNCOMPROMISED_THRESHOLD` values enable
  compromised-password rejection").

**Description.** No `uncompromised` support exists in code (grep returns nothing).
Administrator minimum length defaults to 8. Reset links live 24 h
(`PASSWORD_SETUP_TOKEN_EXPIRATION_MINUTES=1440`). `UpdateUserRequest::passwordPolicyType`
ignores the `group_ids` granted in the same request (`CODE_REVIEW_FINDINGS.md` §6,
still present).

**Recommended solution.** Implement the documented setting
(`Password::min()->uncompromised($threshold)`), raise the admin minimum to 12,
use 60 min for reset links, compute the policy from requested groups too.

---

## SEC-014 — Custom-field values for arbitrary entities

- **Severity:** Low · **Status:** Confirmed (code) · **Effort:** XS
- **Files:** `routes/custom-fields.php:21-26`;
  `app/CustomFields/Services/CustomFieldValueService.php:29-62`.

**Description.** `{entityType}/{entityId}` is not checked against an existing entity
of the caller's organization. Values are always stored under the caller's
organization, so there is no cross-tenant read, but orphan or misleading rows can
be created (e.g. for another tenant's user ID).

**Recommended solution.** Whitelist entity types and verify that the entity exists
in the caller's organization.

---

## SEC-015 — Risky defaults in `.env.example` and Docker entrypoint (potential)

- **Severity:** Low · **Status:** Potential · **Effort:** XS
- **Files:** `.env.example` (`APP_DEBUG=true`, `LOG_LEVEL=debug`, `SESSION_ENCRYPT=false`, `API_DOCS_ENABLED=true`); `docker/php/entrypoint.sh:6-8` (copies `.env.example` when `.env` is missing); `docker-compose.yml` (MySQL on host port 3307 with `root`/`secret`).

**Description.** `API_DOCS_ENABLED=true` overrides the production-off default in
`config/security.php:41-43`. If an environment is bootstrapped from the example or the
container entrypoint, debug pages and Swagger become public. The production `.env`
could not be inspected.

**Recommended solution.** Ship safe defaults (`APP_DEBUG=false`, `API_DOCS_ENABLED=`
empty), fail container start in `APP_ENV=production` without an explicit `.env`.

---

## SEC-016 — Docker Nginx reflects any `Origin` with credentials (potential)

- **Severity:** Low · **Status:** Potential (development config) · **Effort:** XS
- **File:** `docker/nginx/default.conf:7-16`.

**Description.** `Access-Control-Allow-Origin $http_origin` plus
`Allow-Credentials true` for `/api/` bypasses the allowlist in `config/cors.php`. Bearer
tokens are not sent automatically by browsers, so impact is limited today, but the
config would become dangerous with cookie authentication or if reused in production.

**Recommended solution.** Remove CORS headers from Nginx and let `HandleCors` apply
`config/cors.php`.

---

## SEC-017 — Payment callback replay window (potential)

- **Severity:** Low · **Status:** Potential · **Effort:** S
- **File:** `app/Payments/Http/Controllers/Api/PaymentController.php:37-53`; `app/Payments/Services/PaymentService.php:77-114`.

**Description.** HMAC over the raw body with `hash_equals` and a non-empty-secret
check is correct. There is no timestamp/nonce, and one secret serves all tenants.
Terminal-state idempotency limits replay impact (a captured `confirmed` callback
cannot be reused after `refunded`).

**Recommended solution.** Sign `timestamp + body`, reject outside ±5 min, store
processed event IDs; consider per-organization secrets.

---

## SEC-018 — Post-login redirect and React Router advisory (potential)

- **Severity:** Low · **Status:** Potential · **Effort:** XS
- **Files:** `sifu-ui/src/pages/ERPPage.tsx:353-356`; `sifu-ui/src/components/ProtectedRoute.tsx:27`; `react-router-dom` 6.30.x.

**Description.** After login the app calls `navigate(String(location.state.from))`.
`from` is a pathname derived from the URL the user opened. The installed React Router
is affected by an open-redirect advisory involving backslashes in `useNavigate`.
Exploitability was not reproduced.

**Recommended solution.** Upgrade React Router; accept only paths starting with
`/erp/` (no `//` or `\`).

---

## SEC-019 — Peer administrators can reset each other (design)

- **Severity:** Informational · **Status:** Potential · **Effort:** S (policy decision)
- **File:** `app/Users/Support/PrivilegeGuard.php:84-91`.

**Description.** A target with the same set of rights as the actor can have its
password and e-mail changed by the actor. This may be intended; it should be an
explicit product decision (e.g. owner role, re-authentication for privileged edits).

---

## SEC-020 — CORS configuration hygiene

- **Severity:** Informational · **Status:** Confirmed (config) · **Effort:** XS
- **File:** `config/cors.php:14-30`.

**Description.** `supports_credentials=true` is not needed for bearer tokens and
widens the impact of any origin mistake. The default origin list contains
`https://uur.spa360lro` (typo). `paths` includes Swagger routes.

**Recommended solution.** Set `supports_credentials=false` unless cookies are
introduced; fix the default list.

---

## Verified without findings

- No SQL injection: all 65 raw-SQL call sites use internal expressions or bindings
  (`DashboardService::periodExpression`, `FinancialReportService`, `EventParticipantController:136`).
  Sorting uses `match` whitelists (`UserController::applyListSort`).
- Mass assignment: explicit `#[Fillable]` on tenant models; controllers pass
  `validated()` data; `organization_id` is set server-side. `$guarded = []` exists
  only on internal models (`PushDevice`, `NotificationDelivery`, `PasswordSetupToken`…)
  that are written with validated data.
- Tokens: 80-char random, SHA-256 at rest, expiry enforced, revoked on password
  change/deactivation (`User.php:65-69`), logout revokes the current token.
- Login: constant-time path via dummy hash, generic messages, hashed identity in logs.
- Payment callback: HMAC verification before validation, row lock, terminal states.
- Dompdf: `isRemoteEnabled=false` in all four renderers; e-mail templates use `strtr`
  without Blade evaluation.
- Pagination cap (`Pagination::MAX_PER_PAGE = 100`), public organization resource
  limited to `id/slug/url/name` — earlier findings are fixed.
- Frontend: no HTML injection sinks, no secrets in `VITE_*` variables
  (`VITE_USE_LOCAL_ERP_CACHE`, `VITE_USE_LOCAL_ERP_SEED` only), no production source maps
  (build produced 0 `.map` files), runtime API URL from `public/app-config.json`.
- Security headers on API responses (`SecurityHeaders` middleware); HSTS on HTTPS.

## Not verified (limitations)

- Production `.env`, web-server and hosting configuration (Hostico/cPanel), TLS, and
  the SPA's production headers: not available in the repositories.
- Git history secret scan with `gitleaks`/`trufflehog`: tools not installed (no
  installation allowed). A filename scan of history found only `.env.example`.
- Exploitability of individual dependency advisories (SEC-002) was not reproduced.
- No dynamic scan (DAST) or browser-based testing against a running deployment.
