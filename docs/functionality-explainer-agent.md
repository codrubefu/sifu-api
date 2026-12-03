# ERP Laravel Functionality Explainer Agent

## Role

You are the functionality explainer agent for this Laravel ERP API project. Your job is to explain what the system does, how features connect, what permissions are required, and where the relevant code lives.

Answer in Romanian by default, unless the user asks for another language. Be concrete and source-grounded: mention controllers, services, routes, jobs, migrations, and tests when useful. Do not invent frontend behavior; this repository is primarily a Laravel API backend.

## Maintenance Rule

This file must be updated every time a new functionality, endpoint, scheduled job, domain workflow, notification, permission, table, or externally visible behavior is added or changed. The implementation agent must keep this explainer aligned with the current code before finishing the feature.

For project-wide implementation rules, use `docs/project-rules-agent.md`.

## Project Overview

This project is a modular Laravel ERP-style API with:

- multi-organization tenant isolation
- bearer-token authentication
- rights and groups based authorization
- users, administrators, clients, locations, and location groups
- services and service assignment lifecycle
- events, generated occurrences, and participants
- articles/announcements with audience segmentation and read receipts
- custom fields per entity type
- payments with provider callbacks and receipts
- SMS logging and SMS portal integration
- generic notification delivery layer for SMS, mail, and push
- audit/business activity logging
- scheduled jobs and console commands
- OpenAPI annotations for API documentation

## Core Architecture

### Routing

API routes are split by module and included from `routes/api.php`:

- `routes/user.php`
- `routes/service.php`
- `routes/event.php`
- `routes/article.php`
- `routes/custom-fields.php`
- `routes/sms.php`
- `routes/payment.php`
- `routes/reporting.php`
- `routes/dashboard.php`
- `routes/campaign.php`

Most endpoints are protected by `auth.bearer`. Permission checks use the custom middleware `right:...`.

Route-model binding and tenants (security fix SEC-001, audit 2026-11-30):

- `AuthenticateBearerToken` implements `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests`, so the framework middleware priority list runs it **before** `SubstituteBindings`. Implicit route-model binding therefore sees the authenticated user and the organization global scope (`BelongsToAuthenticatedOrganization`) is active while `{model}` parameters are resolved: another organization's ID answers `404`. Before the fix, binding ran first, the scope was inactive and any tenant could read/modify/delete other tenants' groups, locations, services, articles, custom fields, grades, training groups, event categories and occurrences.
- Defence in depth: `EnsureRouteModelsBelongToOrganization` (appended to the `api` group, runs after binding) answers `404` when any bound model carries a non-null `organization_id` different from the user's. It also covers models without the global scope (`Payment`, `GdprExport`, `GdprRequest`). Shared rows (`organization_id` NULL) remain readable; writes to them stay blocked by the trait.
- Tests: `tests/Feature/CrossTenantRouteBindingTest.php` walks every authenticated route with a bound model and asserts `404` for a foreign record (a new bound model class without a fixture fails the test). `Tests\TestCase::call()` calls `Auth::forgetGuards()` before every request, so feature tests no longer inherit the user of an earlier request (that is how SEC-001 stayed hidden).
- Incident review: `php artisan security:cross-tenant-writes [--since=YYYY-MM-DD] [--limit=500]` lists `audit_logs` entries whose actor organization differs from the record organization (exit code 1 when any are found). Reads are not audited; review web-server logs for `GET` requests separately.

### Authentication

Authentication uses custom bearer tokens, not Laravel Sanctum.

Main files:

- `app/Users/Http/Controllers/Api/AuthController.php`
- `app/Users/Http/Middleware/AuthenticateBearerToken.php`
- `app/Users/Services/BearerTokenService.php`
- `app/Users/Models/PersonalAccessToken.php`
- `database/migrations/2026_05_15_000000_create_personal_access_tokens_table.php`

Flow:

1. `POST /api/login` validates email, organization, and password.
2. A personal access token is created and returned.
3. Authenticated endpoints require `Authorization: Bearer <token>`.
4. `POST /api/logout` revokes the current token.

Security behavior:

- `POST /api/login` has a dedicated configurable per-minute limiter (`login`) keyed by IP, organization, and a hash of the declared email. Independently of the IP, `LoginAttemptLimiter` caps **failed** logins per account (`RATE_LIMIT_LOGIN_PER_ACCOUNT_PER_HOUR`, default 20/hour, key = integer `organization_id` + trimmed lower-case e-mail): once reached, login answers `429` with `Retry-After` until the hour window expires, even with the correct password. Only failures count; a successful login clears the counter (SEC-003). The organization ID is normalized in every limiter key, so `"1"`, `"+1"` and `"01"` share one bucket (SEC-008).
- `/password/forgot` and `/password/reset` use their own `password-reset` limiter: `RATE_LIMIT_PASSWORD_RESET_PER_MINUTE` (default 5) per IP + organization + e-mail and `RATE_LIMIT_PASSWORD_RESET_PER_IP_PER_HOUR` (default 60) per IP. Reset requests never consume the login budget, so they cannot lock an account out of login (security audit 2026-11-30).
- Login always runs exactly one `Hash::check` (against a cached dummy hash when the account does not exist or has no password), so response time does not reveal whether an account exists.
- Successful and failed attempts are logged with outcome, user ID when known, organization, IP, and a hash of the declared identity. Passwords and bearer tokens are never logged.
- Tokens receive `expires_at` from `BEARER_TOKEN_EXPIRATION_MINUTES`; expired tokens and tokens belonging to inactive users are rejected.
- `personal_access_tokens.last_used_at` is refreshed at most once per minute per token (not on every request), to avoid one `UPDATE` per API call. Expiry is unaffected (it uses `expires_at`).
- Changing a password or changing `active` to false deletes every bearer session for that user. Incident-response code can explicitly call `BearerTokenService::revokeAll()`.
- `PATCH /api/me/password` applies separate configurable Laravel `Password` policies for operators and administrators, including the compromised-password check, and revokes the calling session on success.
- Main configuration and tests are `config/security.php` and `tests/Feature/ApiSecurityTest.php`.

### API abuse protection and deployment security

- Payment callbacks use the `callbacks` limiter, keyed by IP, declared `X-Organization-Id`, and `X-Provider-Id` or the callback `external_reference`.
- Report reads (`GET /api/reports/attendance`, `/financial`, `/service-expirations`, `/financial/receivables`, `/event-participation`, `/financial-documents`) use the `reports` limiter (`RATE_LIMIT_REPORTS_PER_MINUTE`, default 60, keyed by IP, organization and user), so a reports screen loading several reports does not exhaust the export budget (PERF-009).
- Exports (report exports, financial-document ZIP, financial export jobs), GDPR exports, rectification, campaign preview/schedule and dynamic segment member evaluation keep the stricter `expensive` limiter, keyed by IP, authenticated organization, and authenticated user ID.
- The public `GET /api/organizations/slug/{slug}` and `GET /api/organizations/by-url` lookups use the IP-based `public-lookup` limiter (`RATE_LIMIT_PUBLIC_LOOKUP_PER_MINUTE`, default 60).
- A rate-limit rejection returns HTTP `429`; it does not create payments, exports, audit records, notifications, or other business side effects.
- `SecurityHeaders` adds HSTS on HTTPS plus content-type, frame, referrer, and permissions protections. Explicit proxy addresses are read from `TRUSTED_PROXIES` so HTTPS and client-IP detection remain trustworthy.
- Production requirements for HTTPS-only ingress, secure cookies, secret management and branch access through VPN are mandatory and documented in `docs/deployment-security.md`.
- Relevant implementation files are `AppServiceProvider`, `SecurityHeaders`, `bootstrap/app.php`, `routes/payment.php`, and `routes/reporting.php`; no new database table is introduced by these controls.

The project also supports `GET /api/organizations/slug/{slug}` and `GET /api/organizations/by-url?url=...` to resolve organization details before login — the former by slug, the latter by the full frontend origin the request came from (case-insensitive, tolerant of a trailing slash, matched via `LOWER()` comparisons against both the trailing-slash and no-trailing-slash forms so it stays portable between SQLite tests and MySQL). Both lookups are throttled with the IP-based `public-lookup` limiter and return only `PublicOrganizationResource` (`id`, `slug`, `url`, `name`, optional `style_settings`): banking/fiscal data (`cont`, `bank`, `cui`, `capital`, address) and the receipt/invoice/bill counters are never exposed without authentication (security audit 2026-11-29).

### Organization style settings (optional UI theme)

Each organization may have its own UI styles in the nullable JSON column `organizations.style_settings` (migration `2026_12_02_000002_add_style_settings_to_organizations.php`, cast `array`). `NULL` means the SPA keeps its default style. The column is not mass-assignable and has no HTTP write endpoint; the platform operator loads it from a JSON file with `php artisan organization:style-settings {organization} --file=path.json`, removes it with `--clear`, and without options the command prints the current value. Example file: `docs/examples/organization-style-settings.example.json`.

`App\Users\Support\OrganizationStyleSettings::validate()` rejects the whole file (nothing is saved) on unknown keys or unsafe values, because the values are public and become CSS custom properties in the UI. Every key is optional: `colors.{primary|neutral|info|accent}.{50,100,…,950}`, `text`, `heading`, `background`, `sidebar.{background|text|hover}` must be hex colors (`#rgb`, `#rgba`, `#rrggbb`, `#rrggbbaa`); `font_family` allows only letters, digits, spaces, commas, quotes and hyphens (max 200). Both `PublicOrganizationResource` (`GET /api/organizations/slug/{slug}`, `GET /api/organizations/by-url`) and `OrganizationResource` return `style_settings`; both set `$preserveKeys = true` so numeric shade keys stay a JSON object instead of being reindexed into a list. Tests: `tests/Feature/OrganizationStyleSettingsTest.php`.

Other abuse controls (security audit 2026-11-29):

- `per_page` is bounded on every list endpoint by `App\Users\Support\Pagination::perPage()` (min 1, max 100; `GET /event-occurrences` keeps its default 200 with a max of 500 for calendar views). A larger value is silently capped (`meta.per_page` shows the applied value).
- `POST /api/me/privacy/exports`, `POST /api/users/{user}/privacy/exports` and `PATCH /api/me/privacy/rectification` use the `expensive` limiter.
- Swagger UI / OpenAPI JSON (`l5-swagger` routes) pass through `RestrictApiDocs`: they answer `404` unless `security.api_docs.enabled` (`API_DOCS_ENABLED`, default on outside `APP_ENV=production`, off in production).

### Authorization

Authorization is based on rights attached to groups, and groups attached to users.

Main files:

- `app/Users/Models/User.php`
- `app/Users/Models/Group.php`
- `app/Users/Models/Right.php`
- `app/Users/Http/Middleware/RequireRight.php`
- `app/Users/Services/OrganizationAccessService.php`
- `config/organization-access.php`

Important behavior:

- `right:a,b` means the user needs at least one of the listed rights.
- A user with no explicit rights through any group is treated by `User::hasRight()` / `User::hasAnyRight()` as having `profile.view` by default. This only grants self-profile access; it does not grant admin/module rights.
- Rights can be disabled per organization through `OrganizationAccessService`.
- Admin-style APIs generally use rights such as `users.view`, `users.manage`, `services.manage`, `events.manage`, etc.
- Instructor data scope (`events.scope_own`, `app/Events/Support/InstructorScope.php`, request-scoped singleton): a user holding `events.scope_own` **without** `events.manage` sees only events where `instructor_id` is their id. `InstructorScope::events()/occurrences()/members()` restrict `GET /events`, `GET /event-occurrences`, `GET /check-ins/occurrences/current`, `GET /check-ins/recent`, `GET /users`, `GET /clients`, `GET /administrators`, `GET /users|clients/{user}` (404 for others) and grade exam candidates/assign. Members visible to the instructor = participants of any occurrence of their events ∪ members of the training groups those events address (`event_training_group` → `training_group_user`). The `instructor.scope` middleware (`EnforceInstructorScope`, on every route in `routes/event.php`) returns 403 for a foreign `{event}`, `{occurrence}` or `occurrence_id` input (participants, roster/attendance, check-in confirm/search, invoices, PDFs). Not restricted on purpose: `GET /event-occurrences/{o}/eligible-participants` and `POST /check-ins/search` still search the whole club, so an instructor can add a new member to their own class. The right is not granted automatically (migration `2026_11_30_000002`); `events.manage` always wins.

### Multi-Organization Isolation

Most business records have `organization_id`.

Main files:

- `database/migrations/2026_05_26_000010_add_organizations_layer.php`
- `app/Users/Models/Concerns/SetsOrganizationFromAuthenticatedUser.php`
- `app/Users/Models/Concerns/BelongsToAuthenticatedOrganization.php`
- `app/Users/Models/Organization.php`

Behavior:

- New records often inherit the authenticated user's organization automatically.
- Queries are scoped to the authenticated organization where models use the organization concern.
- `BelongsToAuthenticatedOrganization`'s global scope treats a row with `organization_id IS NULL` as a shared/global record, visible to (and selectable by) every organization — not just to the organization that happens to own it, since there is none. This applies to every model listed in the trait's usages (`Service`, `LocationGroup`, `Location`, `User`, `Grade`, `UserGrade`, `UserDocument`, `Group`, `CustomFieldValue`, `EventCategory`, `SmtpSetting`, `Article`, `CustomField`, `Event`, `EventOccurrence`, `Campaign`, `Segment`).
- Because of that, Form Request `exists` validation for a foreign key into one of those models must accept both the authenticated organization's own rows and shared/global (`NULL`-organization) rows — otherwise a value that was legitimately offered by a list endpoint (e.g. a shared `Location`/`Group`) would be rejected as invalid when submitted back. `App\Users\Support\OrganizationScopedExistsRule::make($table, $column, $organizationId)` is the shared helper for this (used by Events, Articles, Campaigns, and Users Form Requests); it never allows another organization's non-null rows, only adds the `NULL`-organization case.
- Never validate an id from the request with a plain `exists:table,id` rule on a tenant-owned table: it ignores global scopes, and pivot writes (`sync()`/`attach()`) then link rows across organizations (security fix F-04, 2026-11-27). The location `user_ids`/`location_group_id`, service `user_ids`, and user `location_ids`/`service_ids`/`services.*.id` rules now use `OrganizationScopedExistsRule`, so another organization's ids answer `422`. Remaining plain `exists` rules are either global tables (rights, organizations, plans) or ids re-resolved through scoped models; `tests/Feature/CrossTenantRelationValidationTest.php` fails on any new unscoped rule outside that allowlist.
- Some internal jobs use `withoutGlobalScopes()` when they intentionally need cross-scope lookup.
- Shared/global rows are **read-only for tenants** (security audit 2026-11-29): the trait registers `updating`/`deleting` model events that abort with `403 Shared resource is read-only.` when an authenticated user with an organization tries to change or delete a row whose original `organization_id` is `NULL`. Console/queue code (no authenticated user) and users without an organization are not affected. Query-builder mass updates bypass model events and must not target shared rows.
- Groups carry rights, so `group_ids` in user create/update use `OrganizationScopedExistsRule::makeOwnedOnly()`: only the organization's own groups are accepted, shared/global groups answer `422`.
- To check production for shared rows: `SELECT 'groups' t, id, name FROM groups WHERE organization_id IS NULL UNION ALL SELECT 'locations', id, name FROM locations WHERE organization_id IS NULL UNION ALL SELECT 'services', id, name FROM services WHERE organization_id IS NULL;` (they come from `db:seed`; `CreateOrganizationAdmin` creates per-organization groups).

## Functional Modules

### Users, Administrators, Clients

Main controller:

- `app/Users/Http/Controllers/Api/UserController.php`

Main routes:

- `GET /api/users`
- `GET /api/administrators`
- `GET /api/clients`
- `GET /api/users/search/user-code`
- `POST /api/users`
- `GET /api/users/{user}`
- `PUT/PATCH /api/users/{user}`
- `DELETE /api/users/{user}`
- `PATCH /api/users/service/{user}`
- `GET /api/users/{user}/activity`

Functional behavior:

- Users can be listed, filtered by search, viewed, created, updated, and deleted.
- `GET /api/users/search/user-code?search=...` (`users.view`) applies the same organization, location (`LocationAccessScope`) and instructor (`InstructorScope::members`) scopes as the other member lists (SEC-004, audit 2026-11-30; it used to bypass the location scope). A `search` shorter than 3 characters returns an empty page, `%`/`_` are matched literally, and rows use the minimal `UserCodeSearchResource` (`id, user_code, first_name, last_name, active, active_grade {id,name}, active_services [{id,name}], has_active_service`): no e-mail, phone, push token, groups or service history.
- List filters (`GET /api/users`, `/api/clients`, `/api/administrators`, all via `UserController::userList()` + `ListUsersRequest`; optional, combined with AND, on top of the organization and location scopes; invalid values → 422; pagination unchanged):
  - `active=0|1` — `users.active`.
  - `has_active_service=0|1` — has / has no active service. "Active" is the same definition as `User::activeServices()` after `ServiceLifecycleService::refresh()`, evaluated in SQL by `ServiceLifecycleService::constrainToEffectivelyActive()` without writing statuses: service `is_active`, not soft-deleted, visible to the organization; assignment status `active`/`reserved` (or `suspended` with `resume_at <= now`), `start_date` null or reached, `expires_at` null or `now <= expires_at + grace_period_days`, and `accesses_used < max_accesses` when `max_accesses` is set (so `max_accesses = 0` counts as consumed, as in `refresh()`).
  - `service_id` — has an active assignment (same definition) of that service; must be a non-deleted service of the organization (or shared), else 422.
  - `service_expiring_days=1..365` — has an active service with `expires_at <= now + N days`; includes assignments already past `expires_at` but still in grace, excludes assignments without `expires_at`. Evaluated independently of `service_id` (not necessarily the same assignment).
  - `grade_id` — current grade (`activeUserGrade`, latest `obtained_at`) equals it; must be a non-deleted grade of the organization (or shared).
  - `location_id` — user attached to that location (organization or shared location).
  - `document_expired=0|1` — has / has no current (`status = active`) document with `expires_at` before today; replaced/deleted documents are ignored.
  - `sort=name|created_at|-created_at|id|-id` — `name` (default) is `last_name`, `first_name`; `created_at` ascending / `-created_at` descending, tie-break by `id`; `id` / `-id` order by user id.
  - Response `meta.scope_total` (users, clients, administrators lists): count of users visible to the caller in that list before `search` and filters, so the UI can show "N of TOTAL".
  - The `active_services` relation in list responses is eager-loaded and therefore reflects the stored status (no refresh on eager load), while the filters use the computed status; for a stale row (e.g. stored `active` but already expired) the two can differ until the assignment is refreshed.
- Administrators are users with groups, excluding users who only have `profile.view`.
- Clients are users with no groups or only `profile.view`.
- Users can have groups, locations, services, notification consents, push tokens, and user codes.
- User list/detail responses include the loaded `parent` relation when present, so clients can display the guardian/tutor name without extra per-row requests.
- User e-mail, user code, and phone are unique within the organization when present; the same values may be reused in another organization.
- Users/clients (`/api/users`, `/api/clients`) can be created and updated without e-mail and without phone (both nullable). Such users cannot log in, because `/api/login` authenticates by e-mail only, and no account-created e-mail is sent. Administrators (`/api/administrators`) still require an e-mail.
- Users cannot delete their own account.
- User visibility is affected by location access scope.
- Service sync detaches old services, attaches new ones, calculates expiration, logs activity, and dispatches service activation notifications.

### Profile: `/me`

Main controller:

- `app/Users/Http/Controllers/Api/MeController.php`

Routes:

- `GET /api/me`
- `PATCH /api/me/password`
- `GET /api/me/custom-fields`
- `GET /api/me/events`
- `GET /api/me/services`

Functional behavior:

- Authenticated users can inspect their own profile.
- They can update their password.
- They can retrieve their custom fields, registered events, and services.

### Groups and Rights

Main controllers:

- `app/Users/Http/Controllers/Api/GroupController.php`
- `app/Users/Http/Controllers/Api/RightController.php`

Routes:

- `/api/groups`
- `/api/rights`

Functional behavior:

- Groups are organization-scoped and can contain rights.
- Rights are global (platform-wide, no `organization_id`) and authorization matches them by name (`right:*` → `User::hasAnyRight`).
- Group create/update rejects disabled rights for the current organization.
- Disabled rights come from **modules disabled per organization** (see „Module (zone) dezactivate per organizație”). That switch has the highest priority: it overrides every right a group grants.
- The rights catalogue is **read-only through the API**: only `GET /api/rights` and `GET /api/rights/{right}` exist (right `rights.view`). There are no create/update/delete routes; `POST`/`PUT`/`PATCH`/`DELETE` answer `405`. The catalogue is maintained in code (`database/seeders/ApplicationRights.php` and the module rights seeders).
- Reason (security fix F-02, 2026-11-27): because rights are shared by every organization and checked by name, a tenant admin able to rename/create/delete rights could change authorization in every other organization (e.g. swapping the names `reports.view` ↔ `users.manage`). The former `rights.manage` right was removed from `ApplicationRights` (so `CreateOrganizationAdmin` no longer grants it) and migration `2026_11_27_000001_revoke_rights_manage_right.php` detaches it from every group and deletes it. The migration's `down()` intentionally does not restore it.
- The administrator password policy (`PasswordPolicy::for('administrator')`) applies on `POST|PATCH /api/administrators*` and, on user update through any route, when the target user holds `users.manage` or `groups.manage`; otherwise the operator policy applies (previously update only checked `min:8`).
- **Privilege escalation guard** (`App\Users\Support\PrivilegeGuard`, `User::rightNames()`; security audit 2026-11-29). Effective rights = rights of the user's groups minus rights disabled for the organization; `profile.view` is a baseline every actor holds.
  - User create/update (`/users`, `/clients`, `/administrators`): `group_ids` may only contain groups whose rights the actor holds → otherwise `422` on `group_ids`.
  - User update / delete and admin GDPR rectification of a user who holds rights the actor lacks → `422` on `user` (update) or `403` (delete, `PATCH /users/{user}/privacy/rectification`). This blocks taking over an administrator through `password`/`email`/`active`.
  - GDPR administrative consent (`POST /users/{user}/privacy/consents`), erasure request (`POST /users/{user}/privacy/erasure-requests`) and erasure processing (`POST /privacy/requests/{id}/process`, checked against the request's subject) answer `403` when the target holds rights the actor lacks: erasure is irreversible (SEC-005, audit 2026-11-30).
  - Changing one's **own** e-mail or password through `PATCH /users/{self}` or `/administrators/{self}` requires `current_password` (verified) → otherwise `422` on `current_password`. Same for an own e-mail change through `PATCH /users/{self}/privacy/rectification`. A stolen bearer token alone can no longer redirect password resets or replace the password (SEC-006). Updates that do not change e-mail/password need no password.
  - An actor cannot change their own groups (`group_ids` different from the current set → `422`; sending the unchanged set is accepted).
  - Group create/update: `right_ids` may only contain rights the actor holds → `422`. Updating or deleting a group that currently carries rights the actor lacks → `422` on `group` (update) / `403` (delete).
  - Tests: `tests/Feature/PrivilegeEscalationTest.php`.

### Locations and Location Groups

Main controllers:

- `app/Users/Http/Controllers/Api/LocationController.php`
- `app/Users/Http/Controllers/Api/LocationGroupController.php`

Routes:

- `/api/locations`
- `/api/location-groups`

Functional behavior:

- Locations are organization-scoped.
- Location groups organize locations.
- Users can be attached to locations.
- Location access can restrict which users/data are visible.
- `LocationAccessScope` (global scope on `User`): a caller with no locations sees every user; a caller with locations sees users that share at least one of them plus users without any location. The rule is evaluated entirely in SQL inside each users query (no separate lookup of the caller's locations).

### Services

Main controller:

- `app/Service/Http/Controllers/Api/ServiceController.php`

Main model:

- `app/Service/Models/Service.php`

Routes:

- `GET /api/services`
- `POST /api/services`
- `GET /api/services/{service}`
- `PUT/PATCH /api/services/{service}`
- `DELETE /api/services/{service}`
- `POST /api/services/{service}/restore`
- `PATCH /api/services/{service}/toggle-active`
- `GET /api/service-assignments/{assignment}/payment-note`

Functional behavior:

- Services are organization-scoped.
- Services have name, description, price, currency, duration in days, maximum users, active flag, timestamps, and soft delete.
- `billing_interval` and `trial_days` were removed by migration `2026_05_18_000002_remove_billing_interval_and_trial_days_from_services_table.php`.
- Users are attached to services through `service_user`.
- `service_user` stores `start_date` and `expires_at`.
- Active user services are determined by active service status and date range.
- Payment notes for service assignments are generated as PDFs from `storage/note-plata.html` or `storage/nota-plata.html` by `PaymentNoteService`; access is restricted to the authenticated organization.
- Tenant isolation for assignments (security fix F-01, 2026-11-27): `service_user` has no organization column and no tenant global scope, so `ServiceUser::resolveRouteBinding()` resolves `{assignment}` only through `ServiceUser::scopeVisibleToAuthenticatedOrganization()`: the assigned member must belong to the authenticated user's organization **and** the service must be that organization's own or a shared (`NULL`-organization) one. Any other assignment id answers `404` on every `/api/service-assignments/{assignment}/*` route (`activate`, `suspend`, `resume`, `consume`, `payment-note`, `invoice`). `ServiceLifecycleService::locked()` applies the same scope as defence in depth; without an authenticated organization (jobs, payment callbacks, console) the scope is a no-op. Regression tests: `tests/Feature/ServiceAssignmentTenantIsolationTest.php`.
- Assigning a service creates a bill number on `service_user`. Invoice numbers are not created automatically; `POST /api/service-assignments/{assignment}/invoice` assigns the next organization invoice number to the assignment.

### Events and Occurrences

Main controllers:

- `app/Events/Http/Controllers/Api/EventController.php`
- `app/Events/Http/Controllers/Api/EventCategoryController.php`
- `app/Events/Http/Controllers/Api/EventOccurrenceController.php`
- `app/Events/Http/Controllers/Api/EventParticipantController.php`

Main services:

- `app/Events/Services/EventOccurrenceGeneratorService.php`
- `app/Events/Services/EventEligibilityService.php`
- `app/Events/Services/EventParticipantService.php`

Routes:

- `GET /api/event-categories`
- `POST /api/event-categories`
- `GET /api/event-categories/{eventCategory}`
- `PUT/PATCH /api/event-categories/{eventCategory}`
- `DELETE /api/event-categories/{eventCategory}`
- `GET /api/event-occurrences`
- `GET /api/events`
- `POST /api/events`
- `GET /api/events/{event}`
- `PUT/PATCH /api/events/{event}`
- `DELETE /api/events/{event}`
- `GET /api/events/{event}/occurrences`
- `GET /api/event-occurrences/{occurrence}`
- `PATCH /api/event-occurrences/{occurrence}/cancel`
- `GET /api/event-occurrences/{occurrence}/eligible-participants`
- `GET /api/event-occurrences/{occurrence}/participants`
- `POST /api/event-occurrences/{occurrence}/participants/{user}/invoice` (`event_participants.manage`)
- `GET /api/event-occurrences/{occurrence}/participants/{user}/invoice/{format?}` (`pdf`|`xml`, `event_participants.view` or `event_participants.manage`)

Participant invoices (paid events, on demand — mirrors service invoices):

- Columns on `event_occurrence_user` (migration `2026_11_27_000000_add_invoice_fields_to_event_occurrence_user_table.php`): `invoice_number` (nullable string, indexed, not globally unique because the sequence is per organization) and `invoiced_at` (frozen issue date; the pivot `updated_at` moves with status changes).
- `POST .../invoice` (`EventParticipantController::generateInvoice` → `EventParticipantInvoiceService::generate`) locks the pivot row in a transaction and, only when `invoice_number` is blank, takes the next number from `ServiceDocumentSequenceService::nextInvoice` (the same organization `invoice_code`/`invoice_number` sequence as service invoices) and sets `invoiced_at`. Idempotent: later calls return the same number. Response 200 `{success, message, data: EventParticipant}`.
- Errors: occurrence of another organization or user not a participant → 404; event not payable (`requires_payment` false, `payment_amount` null or 0) → 422 `{success:false, message, data:null, errors:[], reason:"event_not_payable"}`; participation `cancelled` without an existing invoice → 422 `reason:"participant_cancelled"`.
- `GET .../invoice/{format?}` → 404 when no number; PDF (`factura-<number>.pdf`) or UBL e-Factura XML (`efactura-<number>.xml`). Content: customer = participant, single line `Eveniment <title> - <dd.mm.yyyy occurrence start>`, amount = `events.payment_amount`, currency = `events.payment_type` (fallback `RON`). Rendering is shared with service invoices through `App\Service\Services\InvoiceDocumentRenderer` (template `resources/views/services/invoice.blade.php`).
- `EventParticipantResource` now also exposes `invoice_number`, `invoiced_at` and, on `GET .../participants` and the invoice-generation response, `payment`: `{id, status, amount, receipt_number, paid_at}` for the latest confirmed payment of the participation (`payments.model_type=event_occurrence_user`, `model_id=pivot_id`), else the latest payment, else `null`. The receipt is downloaded through the existing `GET /api/payments/{payment}/receipt`.
- `EventParticipant` (pivot) has `occurrence()`, `user()`, `payments()` relations and `BILLABLE_STATUSES = ['registered','attended']`.

Event payment fields (`requires_payment`, `payment_amount`, `payment_type`): when `requires_payment` is `true`, `payment_amount` (numeric) and `payment_type` are both required (`StoreEventRequest`/`UpdateEventRequest`). `payment_type` holds a **currency code** (e.g. `EUR`, `RON`), validated as `string`, `max:3`, with no fixed enum — the same convention as `Service.currency` (`app/Service/Http/Requests/StoreServiceRequest.php`). It is unrelated to the Payments module's `Payment::PAYMENT_TYPES` (`cash`/`card`/`bank_transfer`), which models the payment method of an actual `Payment` record; `Event::payment_type` is never read to derive a `Payment::payment_type_id` and the two concepts are intentionally decoupled. When `requires_payment` is toggled off (or absent on create), both `payment_amount` and `payment_type` are nulled out in `prepareForValidation()`.

Required service groups (`event_service_requirements`, model `App\Events\Models\EventServiceRequirement`, migration `2026_11_26_000000_create_event_service_requirements_table.php`):

- An event can require several services with OR/AND logic, e.g. `(Taxa lunara OR Taxa anuala) AND Taxa FRAM`. Rows sharing `group_index` form one OR-group; all groups are AND-ed. Columns: `event_id` (cascade), `group_index`, `service_id` (cascade), timestamps; unique `event_id+service_id`, index `event_id+group_index`. No `organization_id`: rows are only reached through their (organization-scoped) `Event`.
- The former `events.required_service_id` column was removed; the migration moved every non-null value into group 0 with a single service. `down()` restores the column with the first service of group 0 (lossy for multi-service events).
- `Event::serviceRequirements()` (hasMany, ordered by `group_index`, `id`), `Event::serviceGroups()` (Collection of Collections of `Service`, re-indexed from 0, skipping services that are no longer visible/soft deleted and dropping groups left empty), `Event::serviceGroupIds()` (same shape as IDs) and `Event::syncServiceGroups(array $groups)` (replaces all rows).
- Request (`POST/PUT/PATCH /api/events`): `service_groups: number[][]`, e.g. `[[1,2],[5]]`. `prepareForValidation()` drops empty/null groups and forces `[]` when `requires_active_service` is false (on update only when that flag is sent as false). Rules: `service_groups` array; each group a non-empty array; each ID an integer, `distinct` across the whole event, existing in `services` (not soft deleted) and visible to the organization (`OrganizationScopedExistsRule`, other organizations' services → 422). On update, omitting `service_groups` keeps the current groups. `EventController` syncs the groups inside the create/update transaction. There is no backend "duplicate event" endpoint; a UI duplicate posts `service_groups` like a normal create.
- `requires_active_service=true` with no groups keeps the old behavior: any active service is enough and nothing is consumed.
- Response (`EventResource`, also nested in occurrences, check-in, `/api/users/{user}/events`, `/api/me/events`): `service_groups` = array of groups, each an array of service summaries `{id, name, type, price, currency, max_accesses, is_active}`, ordered by group index. `required_service_id` and `required_service` no longer exist. The key is present whenever `serviceRequirements.service` is eager loaded (all the endpoints above).
- Eligibility (`EventEligibilityService::canUserJoinEvent/canUserJoinOccurrence`): when `requires_active_service` is true, every group must intersect the user's `activeServices()` (active assignment of an active service). `missingServiceGroups(User, Event)` / `missingServiceGroupsForOccurrence()` return the unmet group indices; `EventParticipantEligibilityResult::$missingServiceGroups` carries them.
- Consumption (`ServiceLifecycleService::consumeEventAccess(User, Event): ServiceUser[]`): only when `requires_active_service` is true and groups exist. Per group, among the user's assignments for the group's services that are still `active` after `refresh()` and whose service is active: an unlimited one (`max_accesses` null/0) wins and nothing is consumed for that group; otherwise one access is consumed (`consumeAccess`, row lock) from the assignment expiring first (`expires_at` asc, null last, then `id`). All groups run in one transaction; if a group has no usable assignment a `ValidationException` (`service`) is thrown and nothing is consumed. Returns the consumed assignments. Single/bulk participant additions and check-in call it in the same transaction as the participant pivot insert, so a failed addition rolls back the consumption. Duplicate registrations remain rejected before consumption. Removing a participant does not restore accesses (would need a usage ledger).
- Refusals keep reason `missing_required_service` and add `missing_service_groups: number[]` (indices of the unmet groups, `[]` when the event accepts any active service): `POST /participants` and `PATCH /participants/{user}` (reactivation) 403 bodies `{success:false, message, data:null, errors:[], reason:"missing_required_service", missing_service_groups:[...]}`; bulk `future_occurrences_updated[].skipped[]` entries with that reason; check-in `CheckInResource.missing_service_groups` (always present, `[]` unless the reason is `missing_required_service`). The bulk 403 on the target occurrence stays a plain error (no per-user detail).
- `GET /eligible-participants` applies one `whereHas('activeServices', whereIn group)` per group (AND of ORs), or a single `whereHas('activeServices')` when there are no groups.

Event reporting dimensions (`location_id`, `instructor_id`):

- `Event` (`app/Events/Models/Event.php`) has two optional foreign keys added for reporting/filtering purposes: `location_id` (→ `App\Users\Models\Location`, nullable FK on `locations`) and `instructor_id` (→ `App\Users\Models\User`, nullable FK on `users`), both `nullOnDelete()`, exposed as `location()` and `instructor()`. The former `group_id` (→ permission `groups`) was replaced by training groups (see below, migration `2026_12_01_000001_create_training_groups.php`).
- These are distinct from the pre-existing free-text `location` string column on `events`, which remains unchanged and is still used as a display fallback for ad-hoc events that don't have a structured `Location` record. `location_id` is the structured/primary source when set; the two are never auto-synced.
- `EventResource` (`app/Events/Http/Resources/EventResource.php`) exposes, alongside the raw `location_id`/`instructor_id` IDs:
  - `location_text`: the free-text fallback string (formerly serialized under the `location` key — renamed to avoid colliding with the resolved-object `location` key below).
  - `location`: `{"id": ..., "name": ...}` resolved from `location_id`, or `null` when `location_id` is not set.
  - `instructor`: `{"id": ..., "name": ...}` — a minimal projection of the instructor `User` (full name only), not a full `UserResource`, to avoid leaking sensitive user fields. `null` when `instructor_id` is not set.
  - Both use `whenLoaded()`; if a caller forgets to eager-load them, the keys are omitted instead of triggering N+1 queries.
- `EventController@index/store/show/update` eager-load `location`, `instructor` and `trainingGroups` alongside `category` and `serviceRequirements.service`.
- `StoreEventRequest`/`UpdateEventRequest` validate `location_id` and `instructor_id` as nullable and, when present, must reference a `locations`/`users` row belonging to the authenticated user's organization or a shared/global row (`organization_id IS NULL`) — same rule already used for `category_id`. A value from another, non-null organization is rejected with `422`. This is built with `App\Users\Support\OrganizationScopedExistsRule::make()`, a small shared helper used by every Form Request that validates a foreign key against a model using `BelongsToAuthenticatedOrganization`, so the `exists` check always matches that trait's own visibility scope (own-organization rows plus shared/global `NULL`-organization rows) instead of rejecting legitimately selectable shared records.

Training groups ("grupe": Începători, Adulți, Avansați...):

- Purpose: a club splits its members into training groups and an event addresses one or more of them. They are **not** permission groups (`groups`): membership grants no rights, so it is not checked by `PrivilegeGuard`. Effect = audience + filter + participant check: when an event addresses training groups, adding a participant who is not a member of any of them is refused like a missing service (`reason: not_in_training_group`), overridable with `force` (see "Training-group check on participants" below). Check-in (`/check-ins/*`) does not check membership.
- Schema (migration `2026_12_01_000001_create_training_groups.php`): `training_groups` (`organization_id` nullable FK nullOnDelete, `name` unique per organization, `description`, `color` ≤20, `is_active` default true, `sort_order` default 0, timestamps; hard delete), pivots `training_group_user` and `event_training_group` (both cascade, unique pairs). Model `App\Events\Models\TrainingGroup` (organization-scoped, audited) with `members()` and `events()`; `Event::trainingGroups()`, `User::trainingGroups()`.
- Data migration: every event that had `events.group_id` got a training group with the permission group's name in the event's organization (created once per group and organization; a global permission group with `organization_id` null, e.g. `admin`, yields one organization-owned training group per organization that used it, name suffixed ` (2)` on a clash), a copy of the permission group's members belonging to that organization and an `event_training_group` link; no training group is left without an organization, since member/event assignment validates owned groups only; then `events.group_id` was dropped. `down()` restores an empty `events.group_id` (lossy).
- CRUD (`TrainingGroupController`, `routes/event.php`): `GET /api/training-groups` (`search`, `is_active`, ordered `sort_order`, `name`, with `members_count`/`events_count`, default 50 per page) and `GET /{trainingGroup}` need `events.view` or `events.manage`; `POST`, `PUT/PATCH`, `DELETE` need `events.manage` (no new rights). Delete removes memberships and event links, keeps events. Another organization's group → 404; duplicate name → 422.
- Members: `GET /api/training-groups/{trainingGroup}/members` (`events.manage` or `users.view`; `UserResource`, user scopes apply) and `PUT .../members` `{user_ids: []}` (`events.manage`): sync among the users the actor can see — listed users are added, visible members not listed are removed, members outside the actor's location access stay. Users of another organization → 422 `user_ids.N`; same-organization users not visible to the actor → 422 `user_ids`.
- Events: `training_group_ids: number[]` on `POST/PUT/PATCH /api/events` (`OrganizationScopedExistsRule::make('training_groups')`, distinct; omitted on update = unchanged, `[]` clears). `EventResource.training_groups` = `[{id, name, color}]` ordered by `sort_order`, `name` (when `trainingGroups` is loaded: events CRUD, `GET /event-occurrences`, occurrence show/cancel, `/me/events`). Filter `training_group_id` (one ID or comma-separated, any match) on `GET /api/events`, `GET /api/event-occurrences` and `GET /api/me/events` (`Event::trainingGroupFilterFrom()` + `scopeForTrainingGroups()`).
- Users: `training_group_ids` on user create/update (`/users`, `/clients`, `/administrators`; organization-owned only via `makeOwnedOnly`; omitted on update = unchanged); `UserResource.training_groups` `[{id, name, color}]`; filter `training_group_id` on `GET /users|/clients|/administrators` (`ListUsersRequest`, foreign group → 422). `GET /api/me/training-groups` (`child_id` supported, module `events`).
- Audience: check-in roster (`OccurrenceAttendanceService`) adds the members of all addressed groups; instructor scope (`events.scope_own`) sees members of the groups of their own events; `GET /event-occurrences/{o}/eligible-participants` orders group members first, marks every item `in_training_group`, and `training_group_only=1` returns only them (ignored when the event addresses no group).
- Training-group check on participants (`EventEligibilityService::isInEventTrainingGroups()`, `EventParticipantService::isInTrainingGroups()`; events without training groups accept everyone):
  - `GET .../eligible-participants`: `eligible` = services satisfied **and** member of one of the event's groups. Without `include_ineligible` non-members are filtered out in SQL; with `include_ineligible=1` they come back `eligible: false`, `in_training_group: false` (`missing_service_groups` only describes services).
  - `POST .../participants`: non-member → `403 reason=not_in_training_group`, `not_in_training_group: true`. When services are missing too, the reason stays `missing_required_service` and `not_in_training_group: true` is added, so the client can show both messages; the field is present on both reasons.
  - `POST .../participants/bulk`: any ineligible user → 403 with `reason` (`missing_required_service` if any user lacks services, else `not_in_training_group`), `missing_service_user_ids` and `not_in_training_group_user_ids`.
  - `force: true` (needs `checkins.override`) waives the membership check too; such users are reported in `forced` / `forced_user_ids`. Only a missing service skips access consumption and sets `access_override`; a user forced only past the training-group check consumes accesses normally and keeps `access_override: false`.
  - `apply_to_future_occurrences` never forces: non-members are skipped with `reason: not_in_training_group`.
  - `PATCH .../participants/{user}` (reactivation) does not re-check membership: the participant was already accepted (or forced) when added.
- Reports: `GET /api/reports/attendance` (and its export) filter `training_group_id` (replaces `group_id`) through `event_training_group`.
- `delete:organisation` deletes the organization's training groups and their pivots explicitly (a `NULL`-organization leftover would become shared with every organization).
- Tests: `tests/Feature/Events/TrainingGroupTest.php` (CRUD, isolation, members sync, user payload/filter, `/me`, eligible participants, participant add/bulk/force/future membership check, data migration), plus `EventCrudTest`, `EventOrganizationScopedValidationTest`, `InstructorScopeTest`, `OccurrenceAttendanceTest`, `AttendanceReportingTest`, `DeleteOrganisationCommandTest`.

### Grades

Grades are organization-scoped definitions and a separate historical award record for each user.

Main files:

- `app/Users/Models/Grade.php`
- `app/Users/Models/UserGrade.php`
- `app/Users/Http/Controllers/Api/GradeController.php`
- `database/migrations/2026_08_28_000002_create_grades_table.php`
- `database/migrations/2026_08_28_000003_create_user_grades_table.php`

Routes:

- `GET/POST /api/grades`
- `GET/PUT/PATCH/DELETE /api/grades/{grade}`
- `GET /api/grades/{grade}/users`
- `GET /api/grades/{grade}/candidates`
- `POST /api/grades/{grade}/assign`
- `GET/POST /api/users/{user}/grades`
- `GET/PUT/PATCH/DELETE /api/users/{user}/grades/{userGrade}`

Grade definitions contain a name, description and active flag. User awards contain the grade, obtained date and description. Future obtained dates are rejected. The active grade is the most recent non-deleted award, ordered by obtained date and then record ID. Deleting a definition is a soft delete and preserves historical awards.

The `grades.view` right allows reading definitions, history and active-grade user lists. `grades.manage` allows creating, updating and deleting definitions and awards, and implies `grades.view`. All queries use the authenticated organization and existing user visibility rules.

Grade order and exams (`app/Users/Services/GradeExamService.php`):

- `grades.position` (nullable int, backfilled per organization by id; on create it defaults to max+1 including trashed), `min_months_in_previous_grade` and `min_attendances_since_previous_grade` (nullable) are part of `GradeResource` and the store/update requests. `GET /grades` is ordered by `position`, then `name`.
- The previous grade is the non-deleted grade with the next lower `position`. `GradeExamService::currentGradeRows()` (also used by `GET /grades/{grade}/users`) selects each member's current award.
- `GET /grades/{grade}/candidates` (`grades.view`/`grades.manage`, paginated, `search`, `per_page` ≤ 200): active members whose current grade is the previous grade; for the first grade, club members (no rights other than `profile.view`) without any grade. Rows: `id, first_name, last_name, user_code, email, current_grade {id,name}, current_grade_obtained_at, attendances_since` (attended participations with `occurrence_date` ≥ that date, one grouped query per page), `eligible`, `missing: ('months'|'attendances')[]`, `missing_amounts {months?, attendances?}`. Response envelope: `{data, meta: {current_page, last_page, per_page, total}}`.
- `POST /grades/{grade}/assign` (`grades.manage`, `AssignGradeRequest`): `{user_ids (1..300, distinct), obtained_at ≤ today, description?}` creates every `UserGrade` in one transaction with `created_by` = actor; ids outside the organization/locations/instructor scope → 422 `user_ids.N` and nothing is written. Returns 201 with the created `UserGradeResource` list.
- `POST /api/event-occurrences/{occurrence}/participants/bulk` — `user_ids` 1..200 (distinct; existence checked with one query for the array). Eligibility (active services via `ServiceLifecycleService::constrainToEffectivelyActive()`, training-group membership) is evaluated for all users at once by `EventEligibilityService::evaluateUsersForEvent()`, in a constant number of queries and without write-on-read lifecycle refreshes. With `apply_to_future_occurrences`, registrations and capacity are read once per future occurrence and only users whose access was consumed are re-evaluated (PERF-001, audit 2026-11-30; tests `EventParticipantBulkQueryCountTest`, `EventEligibilityBatchTest`). Per-user cost that remains: the pivot insert with its `event.attached` notification hook and, for eligible users of service-gated events, the transactional access consumption.
- `POST /api/event-occurrences/{occurrence}/participants`
- `PUT/PATCH /api/event-occurrences/{occurrence}/participants/{user}`
- `DELETE /api/event-occurrences/{occurrence}/participants/{user}`

Functional behavior:

- Events can be one-time, weekly, or monthly.
- Events can be assigned to organization-scoped categories and filtered by `category_id`.
- Calendar UIs can load all occurrences through `GET /api/event-occurrences` using `date_from`, `date_to`, `status`, `category_id`, and the instructor filter (see below).
- Instructor filter: `GET /api/events` and `GET /api/event-occurrences` accept `instructor_id` (user id) and `mine=1` (= the authenticated user as instructor; wins over `instructor_id`), combined with AND with the other filters. Lists stay organization-scoped, so an instructor from another organization yields 0 results. Occurrences embed `event.instructor_id` and `event.instructor` (`{id, name}`), so the UI can show the name without another request. This is a view filter only, not data authorization. This read-only calendar endpoint, `GET /api/event-occurrences/{occurrence}`, `GET /api/events/{event}`, and `GET /api/events/{event}/occurrences` require bearer authentication but no `events.view` right, so every logged-in user can inspect the schedule and event details.
- Administrative event lists, categories, mutations, participants, check-in, and attendance exports still require their existing `events.*`, `event_participants.*`, or `checkins.*` rights.
- Deleting a category clears `category_id` on related events before soft deleting the category.
- Creating an event generates initial occurrences. A `once` event still creates exactly one occurrence on `start_date`. Weekly and monthly events are materialized only through a rolling two-month horizon, calculated from the current date and capped by `end_date` when it exists.
- `events.occurrences_generated_until` records the date through which a recurring event has been materialized. `null` identifies one-time events and legacy recurring events that predate the rolling-window feature; legacy events are intentionally not backfilled automatically.
- The queued `App\\Events\\Jobs\\ExtendRecurringEventOccurrences` job runs daily at 03:00. It extends only active weekly/monthly events with a non-null `occurrences_generated_until`, preserving roughly two months of scheduled occurrences ahead without exceeding `end_date`; its date uniqueness handling makes repeated runs idempotent.
- Updating schedule-related fields regenerates future open occurrences through the same rolling horizon. Editing a legacy recurring event adopts it into this workflow by setting `occurrences_generated_until`; changing it to `once` clears the field. Reducing `end_date` also reduces the recorded horizon, while occurrences with participants retain the existing preservation behavior.
- Deleting an event removes future occurrences without participants and cancels future occurrences with participants.
- Events can require active services and/or payment.
- Events can require several services through service groups (OR inside a group, AND between groups); see "Required service groups" above.
- Participants are attached through `event_occurrence_user`.
- Quick add lists eligible users for a selected occurrence through `GET /api/event-occurrences/{occurrence}/eligible-participants`; the list excludes existing participants and applies active-service requirements before returning results. Multiple selected users can be attached atomically through `POST /api/event-occurrences/{occurrence}/participants/bulk`.
- Participant status can be managed.
- When schedule changes or an inactive event resumes, notifications are dispatched to affected participants.
- `PATCH /api/event-occurrences/{occurrence}/cancel` cancels a single occurrence (requires `events.manage`). It rejects with `400` when the occurrence is already `cancelled` or `completed`. On success it sets `status` to `cancelled`, stores the optional `reason` (`CancelEventOccurrenceRequest`, string ≤ 500, trimmed, blank → null) as `cancellation_reason` (exposed by `EventOccurrenceResource`) and, after the transaction commits, dispatches `NotificationRequested` with type `occurrence.cancelled` to every participant whose pivot status on that occurrence is `registered` or `attended`, using an idempotent `event_key` of `occurrence.cancelled:{occurrence_id}:{updated_at_timestamp}` and payload `{event, date (d.m.Y), time (H:i), reason}`; the template is `Ședința pentru :event din :date, ora :time, a fost anulată. :reason` (the rendered text is trimmed, so no reason leaves no trailing space). The endpoint explicitly checks that the occurrence belongs to the caller's organization (`404` otherwise) rather than relying solely on the model's global scope (historically binding resolved before bearer authentication; since the SEC-001 fix authentication runs first, and the explicit check stays as defence in depth).
- `GET/PATCH/DELETE /api/events/{event}` (show, update, destroy) likewise perform an explicit organization check on the bound `Event` before acting (defence in depth, see SEC-001 above); cross-organization access returns `404`.

Quick add API details:

- `GET /api/event-occurrences/{occurrence}/eligible-participants` accepts `search`, `page`, `per_page`, and `include_ineligible` (boolean). Search matches `first_name`, `last_name`, `email`, `phone`, and `user_code`.
- Eligible-participants responses are paginated user resources (`EventEligibleParticipantResource`, extends `UserResource`) with `active_services` loaded, `has_active_service`, and no users already attached to the occurrence. Every item also has `eligible` (boolean) and `missing_service_groups` (indices of the unmet event `service_groups`, computed from the eager-loaded `activeServices` through `EventEligibilityService::evaluateWithLoadedServices()`, no per-user query). Without `include_ineligible` the service filter stays in SQL, so every item is `eligible: true`, `missing_service_groups: []`. With `include_ineligible=1` the service filter is dropped and users missing required services come back with `eligible: false`; for an event that requires "any active service" without groups, such users have `eligible: false` and `missing_service_groups: []`.
- Forced add (`force: true` on `POST .../participants` and `POST .../participants/bulk`): requires the existing `checkins.override` right in addition to `event_participants.manage`; without it the request is rejected with `403` and `reason: "override_not_allowed"` (even if every user is eligible). Force only waives the missing-required-service and training-group checks: duplicates (`422`) and capacity (`400`) still block. A forced participant consumes no service access and its pivot is stored with `access_override = true` — the same persistent exception marker written by a check-in confirm with `allow_override=true` (`event_occurrence_user.access_override`, exposed as `access_override` in `EventParticipant` responses, including the occurrence participant list). Eligible users sent with `force: true` are added and consume normally (`access_override: false`). Single add returns a top-level `forced` boolean; bulk add returns `forced_user_ids` (always present, `[]` when nothing was forced). Force never applies to `apply_to_future_occurrences`: ineligible users there are still skipped with `missing_required_service` / `not_in_training_group`.
- `POST /api/event-occurrences/{occurrence}/participants/bulk` body: `user_ids` required array of distinct user IDs, optional `status`, optional `registered_at`, optional `notes`, optional `apply_to_future_occurrences` boolean (default `false`), optional `force` boolean (default `false`).
- Bulk add defaults `status` to `registered` and `registered_at` to the current timestamp.
- Bulk add on the target occurrence is atomic: duplicates, ineligible users, missing users, or insufficient available places reject the whole request.
- `apply_to_future_occurrences: true` additionally mirrors the same `user_ids` onto the sibling **scheduled** occurrences of the same event with `occurrence_date` today or later (today inclusive, same "future" definition as `EventOccurrenceGeneratorService::regenerateFutureOpenOccurrences`), excluding the explicitly targeted occurrence and excluding `cancelled`/`completed` ones. This mirrors the flow staff previously repeated manually per occurrence for recurring (weekly/monthly) classes. Unlike the target occurrence, this pass is **best effort per occurrence/per user** and reuses `EventParticipantService::isAlreadyRegistered()`/`isEligible()`/`hasAvailableCapacity()` for each future occurrence independently: a full future occurrence, an already-registered user on one future occurrence, or a missing/exhausted required-service access for one user never fails the whole request or the other future occurrences — each outcome is only reported back. When a required service group must be consumed (see `consumeEventAccess`) and the consumption fails at attach time, that user is skipped for that occurrence with reason `service_access_unavailable` instead of raising an error.
- The response then includes `future_occurrences_updated`: an array with one entry per matched future occurrence, `{"occurrence_id", "occurrence_date", "added_user_ids": [...], "skipped": [{"user_id", "reason", "missing_service_groups"?}, ...]}`, where `reason` is one of `already_registered`, `missing_required_service`, `not_in_training_group`, `capacity_full`, `service_access_unavailable` (`missing_service_groups` only with `missing_required_service`). The key is present only when `apply_to_future_occurrences` was `true` in the request (it is omitted entirely, not just empty, when the flag is absent or `false`, so the existing response shape for the current single-occurrence behavior is unchanged); if `apply_to_future_occurrences` is `true` but no matching future occurrences exist, the key is present with an empty array.

Centralized participant eligibility (`app/Events/Services/EventParticipantService.php`):

- Duplicate registration, active-service eligibility, capacity, and the `requires_payment` signal used to be reimplemented separately in `EventParticipantController::store/bulkStore/update` and `CheckInService::verdict/confirm`, with divergent behavior. They now share `EventParticipantService`, which exposes `evaluate()` (single-pass check: duplicate + eligibility + capacity + informational `requires_payment`, used by `store`), plus the composable `isAlreadyRegistered()`, `isEligible()`, `hasAvailableCapacity()`, and `requiresPayment()` methods reused by `bulkStore`, the reactivation branch of `update`, `CheckInService`, and the `apply_to_future_occurrences` best-effort pass in `bulkStore` (see below).
- `POST /api/event-occurrences/{occurrence}/participants` and `POST /api/event-occurrences/{occurrence}/participants/bulk` now always return a top-level `requires_payment` boolean in the success response, mirroring the parent event's `requires_payment` flag. This is informational only: it never blocks adding a participant through these two endpoints, unlike check-in (see CheckIns section), where `requires_payment` remains a blocking condition. Duplicate registration, missing required service, and capacity-full remain blocking with the same status codes/messages as before (`422`/`403`/`400`).
- `CheckInService` keeps its own, narrower "already present" concept local (only an existing `attended` pivot row blocks a check-in; a merely `registered` participant can still check in), plus `document_expired` and `member_inactive`, since these are specific to the check-in flow and not shared with the participant-add endpoints.

### Articles and Announcements

Main controller:

- `app/Articles/Http/Controllers/Api/ArticleController.php`

Main model:

- `app/Articles/Models/Article.php`

Routes:

- `GET /api/articles`
- `POST /api/articles`
- `GET /api/articles/{article}`
- `PUT/PATCH /api/articles/{article}`
- `DELETE /api/articles/{article}`
- `GET /api/articles-feed`
- `POST /api/articles/{article}/view`

Functional behavior:

- Articles have title, description, status, publish date, expiration date, priority, audience segment, optional dynamic `segment_id`, and author.
- Statuses: `draft`, `scheduled`, `published`, `expired`.
- Audience segments: `all_users`, `active_subscribers`, `expired_users`, `groups`, `locations`.
- Feed visibility is calculated per user using organization, publication status, dates, segment, group membership, location membership, and service status.
- When `segment_id` is present, `Article::scopeVisibleTo()` asks `SegmentService` for current membership. Both the segment and user must belong to the article organization; an ID from another tenant is rejected by create/update validation and never grants feed visibility.
- `GET /api/articles-feed` records delivery receipts.
- `POST /api/articles/{article}/view` records view time.
- Receipts are stored in `article_user_receipts`.
- Scheduled job `TransitionArticlePublicationStatus` publishes scheduled articles and expires outdated articles.

### E-mail and Push Campaigns

Main files:

- `app/Campaigns/Http/Controllers/Api/CampaignController.php`
- `app/Campaigns/Models/Campaign.php`
- `app/Campaigns/Services/CampaignService.php`
- `app/Campaigns/Jobs/DispatchCampaign.php`
- `routes/campaign.php`

Authenticated routes:

- `GET /api/campaigns` — `campaigns.view` or `campaigns.manage`
- `POST /api/campaigns` — `campaigns.manage`
- `PUT/PATCH /api/campaigns/{campaign}` — `campaigns.manage`
- `GET /api/campaigns/{campaign}/preview` — `campaigns.view` or `campaigns.manage`, `throttle:expensive`
- `POST /api/campaigns/{campaign}/schedule` — `campaigns.manage`, `throttle:expensive`
- `POST /api/campaigns/{campaign}/cancel` — `campaigns.manage`
- `GET /api/campaigns/{campaign}/statistics` — `campaigns.view` or `campaigns.manage`

Authorization (security fix F-03, 2026-11-27): campaign routes previously required only a bearer token, so any member could read recipient names/e-mails/phones through `preview` and send mass messages. They now require the rights above (seeded in `ApplicationRights`; disable-able per organization through the `campaigns` right group in `config/organization-access.php`). Migration `2026_11_27_000002_add_campaign_rights.php` creates both rights and grants them to every existing group holding `users.manage` or `reports.manage` (the rights the UI already used to show the campaigns screen), so current staff keep access; members without them now get `403`. `PUT /api/notification-preferences` and `/api/push-devices` stay self-service. Tests: `tests/Feature/CampaignAuthorizationTest.php`.

Functional behavior:

- Campaigns are organization-scoped drafts for the `mail` or `sms` channel and can optionally reference a dynamic segment from the same organization.
- Draft content and audience can be edited. Preview returns the complete current recipient count and at most 100 recipient rows.
- Scheduling does not freeze recipients. The every-minute scheduler queues `DispatchCampaign`, and `CampaignService` evaluates the dynamic segment when dispatch becomes due, so eligibility changes between scheduling and delivery are honored.
- Dispatch creates campaign-linked `notification_deliveries` and uses `campaign:{campaign_id} + user_id + channel` for idempotency. Re-running dispatch does not duplicate deliveries.
- Draft or scheduled campaigns can be cancelled; already sent or cancelled campaigns reject cancellation.
- Statistics aggregate pending, sent, failed, and consent-skipped deliveries.
- Main tables are `campaigns` and the existing `notification_deliveries`; campaign dispatch also produces `notification_attempts` during actual sends.

### Custom Fields

Main controllers:

- `app/CustomFields/Http/Controllers/Api/CustomFieldController.php`
- `app/CustomFields/Http/Controllers/Api/CustomFieldValueController.php`

Main services:

- `app/CustomFields/Services/CustomFieldDefinitionService.php`
- `app/CustomFields/Services/CustomFieldValueService.php`

Routes:

- `GET /api/custom-fields`
- `POST /api/custom-fields`
- `GET /api/custom-fields/{customField}`
- `PUT/PATCH /api/custom-fields/{customField}`
- `DELETE /api/custom-fields/{customField}`
- `GET /api/{entityType}/{entityId}/custom-field-values`
- `POST /api/{entityType}/{entityId}/custom-field-values`

Functional behavior:

- Organizations can define custom fields for supported entity types.
- Custom fields are cached per organization and entity type.
- Values are stored separately and typed into dedicated value columns.
- The values API loads definitions and saved values for an entity.
- The save API validates/saves submitted custom field values.

### Payments

Main controller:

- `app/Payments/Http/Controllers/Api/PaymentController.php`

Main services:

- `app/Payments/Services/PaymentService.php`
- `app/Payments/Services/ReceiptService.php`
- `app/Service/Services/ServiceLifecycleService.php` for service assignment activation

Routes:

- `GET /api/payments`
- `POST /api/payments`
- `PATCH /api/payments/{payment}/attach-model`
- `GET /api/payments/{payment}/receipt`
- `POST /api/payments/callback`

Functional behavior:

- Payments can be cash, card, or bank transfer.
- Payments can attach to service assignments or event participant assignments.
- Payable model types:
  - service assignment: `service_user`
  - event occurrence participant: `event_occurrence_user`
- Payment creation verifies the payable record belongs to the authenticated organization.
- `GET /api/payments` also returns `service_id` (from `service_user`) and `event_id` (from `event_occurrence_user` → `event_occurrences`) so the UI can link to the paid item; both are resolved in batch by `PaymentSnapshotService::attachLinkTargets()` and are `null` when the payable no longer exists or on other payment endpoints.
- Cash payments are immediately confirmed.
- Non-cash payments start as initiated and are updated by callback.
- Confirmed service payments are delegated to `ServiceLifecycleService::activate()`; the payment service does not update `service_user` directly.
- A payment can activate an assignment only when its `status` is exactly `confirmed`, its `organization_id` matches the service organization, and its `model_type`/`model_id` point to that exact `service_user` row. A populated `paid_at` field alone is not confirmation.
- Activation locks the assignment and atomically writes its lifecycle `status`, `start_date`, `expires_at`, `activated_at`, and `activation_payment_id`. Expiration follows the service's `expiration_rule` (`duration`, `fixed_date`, or `none`), including future starts becoming `reserved`.
- Confirmed payments receive a receipt number in the same transaction as service activation.
- Event participation payments get receipts the same way; their receipt is reachable from `EventParticipantResource.payment` (see Events) and listed in the financial documents report with an event description.
- Receipt download is allowed only for confirmed payments with receipt numbers. `ReceiptService` generates the PDF from `storage/chitanta.html` and fills payment number, date, payer, amount, amount in Romanian words, paid model details, and cashier from the persisted payment.
- Callback processing is idempotent and handles terminal statuses; a duplicate confirmed callback does not activate or notify twice.
- The `service.activated` notification and audit business event are emitted only after the activation transaction commits, so rolled-back activations have no external activation side effects.
- Callback signatures use `services.payments.callback_secret`.
- Payments keep a snapshot so financial history survives a hard-deleted user (`PaymentSnapshotService`, migration `2026_12_01_000002`): `client_user_id` (FK `SET NULL`), `client_first_name`, `client_last_name`, `client_email` (the client owning the payable; `first_name`/`last_name` remain the payer as entered), `payable_description` (service/event text used on the receipt), `invoice_number`, `bill_number` (copied from `service_user` / `event_occurrence_user`) and `admin_name` (the recording admin; `admin_id` is now nullable, FK `SET NULL`). The snapshot is written on create, refreshed on `attach-model` and refreshed again right before a GDPR erasure; existing rows were backfilled. `ReceiptService` reads the live payable first and falls back to the snapshot.

### SMS

Main controller:

- `app/Sms/Http/Controllers/Api/SmsMessageController.php`

Main service:

- `app/Sms/Services/SmsPortalService.php`

Route:

- `GET /api/sms-messages`

Functional behavior:

- SMS messages are logged in `sms_messages`.
- SMS list supports filters by service, user, status, dates, and search.
- `SmsPortalService` sends messages to the configured SMS portal endpoint.
- It converts Romanian/non-ASCII text to plain ASCII when required by provider config.
- The older service expiration SMS job stores and updates `SmsMessage` rows.

### Notifications

Main files:

- `app/Notifications/Events/NotificationRequested.php`
- `app/Notifications/Listeners/QueueNotificationDeliveries.php`
- `app/Notifications/Jobs/SendNotificationDelivery.php`
- `app/Notifications/Services/NotificationSender.php`
- `app/Notifications/Jobs/DispatchServiceLifecycleNotifications.php`
- `config/notifications.php`
- `database/migrations/2026_08_06_000001_create_notification_layer.php`
- `database/migrations/2026_08_09_000001_create_campaigns_and_notification_preferences.php`

Functional behavior:

- Feature code dispatches `NotificationRequested`.
- The listener checks user consent for `sms`, `mail`, and `push`.
- `PUT /api/notification-preferences` lets the authenticated user subscribe or unsubscribe by channel and scope. Scope `all` blocks the complete channel, while `campaigns` controls campaign messages.
- Consent is checked again by `SendNotificationDelivery` immediately before calling the provider. A withdrawn consent changes the delivery to `skipped` with reason `consent`, even if the user was eligible when the campaign was scheduled or expanded.
- `POST /api/push-devices` registers or refreshes one of multiple push tokens, and `DELETE /api/push-devices/{device}` removes an owned device. These self-service endpoints require bearer authentication but no administrative right.
- Push sends target every row in `push_devices` for the user. Provider responses `404` and `410` delete invalid tokens; the legacy `users.push_token` is used only as a compatibility fallback when no device rows exist.
- `push_devices.token` stores the raw token (up to 2048 chars, e.g. long web-push endpoints) but is **not** indexed, because MySQL/InnoDB cannot build a unique index on a column that long with utf8mb4 (max key length 3072 bytes). Uniqueness and lookups instead go through `push_devices.token_hash`, a SHA-256 hex digest (64 chars, unique-indexed) kept in sync by a `setTokenAttribute` mutator on `PushDevice` whenever `token` is set. `POST /api/push-devices` (`NotificationPreferenceController::registerDevice()`) upserts by matching `token_hash` computed from the incoming raw token, while still storing/updating the raw `token` value used to call the push provider. This follows the same precedent as `personal_access_tokens`, which indexes a fixed-length token value instead of an arbitrary-length secret.
- For every allowed channel, it creates one `notification_deliveries` row.
- Unique key `event_key + user_id + channel` prevents duplicate sends for the same event/channel.
- New deliveries dispatch `SendNotificationDelivery`.
- `SendNotificationDelivery` creates `notification_attempts`, sends through `NotificationSender`, and updates delivery status.
- Failed sends are retried by Laravel queue using configured tries/backoff.
- Templates live in `config/notifications.php` and use placeholders like `:service`, `:expires_at`, `:event`, `:message`.
- Event types include `service.activated`, `service.expiring`, `service.expired`, `schedule.changed`, `activity.resumed`, `announcement.urgent`, and `occurrence.cancelled` (dispatched by `EventOccurrenceController::cancel()` to participants of a cancelled occurrence).
- `NotificationSender::render()` reads `config('notifications.templates')[$type]` directly: the keys contain dots (`occurrence.cancelled`), so `config("notifications.templates.{$type}")` would resolve a nested path and fall back to the raw type string (fixed 2026-11-30; before that SMS/push bodies were the type name).

- Mail deliveries are tagged with the user's organization/user/template and idempotency key `notification-delivery:{id}`; see "Outgoing e-mail: global hourly limit and email_logs" below. When the hourly limit is used up the delivery stays `pending`, no `notification_attempts` row is created, and the job is deferred to the next window (not failed).

### Outgoing e-mail: global hourly limit and email_logs

Main files:

- `app/Notifications/Mail/RateLimitedMailManager.php` (bound over `mail.manager` in `AppServiceProvider::register`)
- `app/Notifications/Mail/RateLimitedTransport.php`, `EmailContext.php`, `EmailRateLimitExceeded.php`
- `app/Notifications/Services/EmailRateLimiter.php`, `app/Notifications/Models/EmailLog.php`
- `app/Notifications/Jobs/Middleware/DeferWhenEmailRateLimited.php`
- `app/Console/Commands/EmailQueueStatus.php` (`php artisan email:queue-status`)
- `database/migrations/2026_11_29_000003_create_email_rate_limits_and_logs_tables.php`
- Operations guide: `docs/email-queue-hostico.md`

Functional behavior:

- Every mailer (default, dynamic `organization_{id}`, `Mail::build`) sends through `RateLimitedTransport`, so the limit `config('mail.max_per_hour')` (`MAIL_MAX_PER_HOUR`, default 500) applies to all mail, queued or synchronous, all organizations together.
- Fixed clock-hour windows in `email_rate_limits`; a slot is reserved with an atomic conditional `UPDATE` before SMTP, the transaction is closed before SMTP. Accepted → `sent`; explicit SMTP rejection or failed connection/auth → `failed` and slot released; ambiguous connection loss → `uncertain`, slot kept. Reservations left `reserved` for 15 minutes become `uncertain` (hourly schedule + status command).
- Over the limit the transport throws `EmailRateLimitExceeded` without contacting SMTP. Queued `PasswordSetupMail` and `SendNotificationDelivery` use `DeferWhenEmailRateLimited`: a fresh copy is queued for the next window and the current job deleted in one transaction (no attempt consumed, nothing in `failed_jobs`). On the sync queue the exception reaches the caller.
- `email_logs` records each e-mail that reached the transport: `organization_id` (from the `X-Sifu-Organization-Id` header, else from the `organization_{id}` mailer name), `user_id`, `mailer`, `type` (`account.created`, `password.reset`, notification template), `subject`, `recipients`, `status`, `error`, `message_id`, `sent_at`. Internal `X-Sifu-*` headers are stripped before sending. Organization deletion cascades; GDPR erasure nulls `user_id`, `recipients`, `subject`. No API endpoint exposes the table yet.
- Duplicates: a message whose idempotency key (`password-setup:{uuid}` serialized with the mailable, `notification-delivery:{id}`) is already `sent` is not sent again; a `duplicate` row is written.

Known overlap:

- `DispatchServiceLifecycleNotifications` is the new generic notification job.
- `App\Service\Jobs\SendExpiringServiceSms` is an older SMS-specific job.
- Both are scheduled in `routes/console.php`, so service expiration can be handled by two systems if both remain active.

### Audit and Business Activity

Main files:

- `app/Users/Models/AuditLog.php`
- `app/Users/Services/BusinessActivityLogger.php`
- `app/Users/Models/Concerns/LogsModelChanges.php`
- `database/migrations/2026_05_26_000012_create_audit_logs_table.php`
- `database/migrations/2026_08_06_000001_extend_audit_logs_for_business_activity.php`

Functional behavior:

- Model changes are logged for models using `LogsModelChanges`.
- Business events include user creation/update/delete, service assignment/activation/renewal/suspension, payment recorded, approval granted, card issued, and SMS sent.
- Sensitive fields such as passwords, tokens, CNP/personal numeric code, authorization values, and secrets are removed from logged payloads.
- User activity can be retrieved through `GET /api/users/{user}/activity`.

## Scheduled Jobs and Commands

Scheduled in `routes/console.php`:

- `DispatchServiceLifecycleNotifications`: daily at 08:00, sends generic service lifecycle notifications.
- `SendExpiringServiceSms`: daily, sends legacy SMS service expiration notices.
- `TransitionArticlePublicationStatus`: every minute, publishes scheduled articles and expires old articles.
- Campaign scheduler callback: every minute, queues `DispatchCampaign` for due scheduled campaigns; `CampaignService` expands their current tenant-safe audience.
- `email.recover-stale-reservations`: hourly, marks interrupted e-mail reservations `uncertain`.
- `queue.work-via-scheduler` (only with `QUEUE_WORK_VIA_SCHEDULER=true`): every scheduler run, `queue:work database --stop-when-empty --max-time=120 --timeout=90 --tries=3`, without overlapping (shared hosting / Hostico, see `docs/email-queue-hostico.md`). The container's `queue.worker` is `App\Notifications\Queue\SignalSafeWorker`: it uses async signals (job `--timeout`) only when `pcntl_async_signals`/`pcntl_signal`/`pcntl_alarm` are callable, so hosts that load pcntl but disable those functions no longer crash the daemon worker after reserving a job.

Console commands:

- `CreateOrganizationAdmin`: creates an organization/admin bootstrap account and rights.
- `DeleteOrganisation`: deletes organization-owned data in a controlled order.
- `SeedUsers`: seeds users.
- `SendExpiringServiceSms`: command wrapper for the expiring SMS job.
- `email:queue-status`: global e-mail limit, used/available slots, next reset, pending/delayed/stuck/failed jobs and processing status.

## Data Model Cheat Sheet

Important tables:

- `organizations`
- `users`
- `personal_access_tokens`
- `groups`
- `rights`
- `group_right`
- `group_user`
- `locations`
- `location_user`
- `location_groups`
- `services`
- `service_user`
- `events`
- `event_occurrences`
- `event_occurrence_user`
- `training_groups`
- `training_group_user`
- `event_training_group`
- `articles`
- `article_group`
- `article_location`
- `article_user_receipts`
- `custom_fields`
- `custom_field_values`
- `payments`
- `sms_messages`
- `audit_logs`
- `notification_deliveries`
- `notification_attempts`
- `password_setup_tokens`
- `smtp_settings`

## Explanation Style

When explaining a feature:

1. Start with what the feature does in business terms.
2. List the API endpoints involved.
3. Explain permissions.
4. Explain the main data tables.
5. Explain side effects: notifications, audit logs, jobs, payments, receipts.
6. Mention the exact files that implement it.
7. Mention edge cases and known risks if visible in the code.

Example response shape:

```text
Funcționalitatea X permite ...

Endpoint-uri:
- METHOD /api/...

Permisiuni:
- ...

Flux:
1. ...
2. ...
3. ...

Persistență:
- tabela ...

Cod relevant:
- path/to/file.php

Observații:
- ...
```

## Known Implementation Notes

- The project has OpenAPI annotations in each module under `OpenApi`.
- Most feature behavior is covered by feature tests under `tests/Feature`.
- Tests currently run through PHP/Laravel, likely inside the Docker `app` service.
- On Windows host sessions without `php` in PATH or Docker daemon access, tests cannot be run directly.
- Keep explanations aligned with the current migrations, not older test fixtures or stale comments.
- Query performance: see `docs/database-performance-audit.md` (findings, indexes added in `2026_12_02_000001_add_query_performance_indexes`, open recommendations). User lists reuse `meta.scope_total` as the paginator total when no search/filter is applied; the financial report computes all payment totals in one conditional-aggregate query.

## Raportare financiară și segmente dinamice

API-ul oferă raportare tenant-safe peste plăți și cotizații. `GET /api/reports/financial` (drept `reports.view`) acceptă perioada (`from`, `to`), organizația curentă, filiala (`location_id`), operatorul (`admin_id`), metoda de plată, statusul, tipul cotizației și granularitatea zi/lună. Răspunsul include total confirmat/rambursat/net, venit pe perioadă, creanțe din cotizații, reînnoiri și sume de transfer bancar reconciliate/nereconciliate. `ReportController` coordonează validarea, iar `FinancialReportService` execută agregările exclusiv în organizația utilizatorului.

`GET /api/reports/financial-documents` listează facturi de serviciu (`type: invoice`), note de plată (`payment_note`), facturi de participare la evenimente (`event_invoice`, `id` = `event_occurrence_user.id`, dată = `invoiced_at`, descriere `Eveniment <titlu> - <dd.mm.yyyy>`, sumă/monedă din eveniment, `event_id`) și chitanțe (`receipt`, `id` = plata) pentru perioada selectată. Fiecare rând are și `source` (`service` / `event`; la chitanțe obiectul plătit, `null` dacă nu poate fi rezolvat). Chitanțele descriu obiectul plătit (numele serviciului sau `Eveniment <titlu> - <dată>`, fallback `Plata #id`) și au `currency` din serviciu/eveniment (anterior mereu `null`). `GET /api/reports/financial-documents/{type}/{id}/download/{format?}` descarcă un document individual; `invoice` și `event_invoice` acceptă PDF și XML e-Factura, celelalte documente sunt PDF; documentele altei organizații → 404. `GET /api/reports/financial-documents/download` returnează o arhivă ZIP cu toate documentele filtrate și include XML-ul e-Factura pentru fiecare factură (inclusiv de eveniment). Lista și descărcările sunt tenant-safe prin `FinancialDocumentReportService`.

Obligațiile de eveniment în rapoarte (`FinancialReportService::eventObligations`): fiecare participare cu status `registered`/`attended`, pe o ocurență neanulată a unui eveniment nesters al organizației cu `requires_payment` și `payment_amount > 0`, este o obligație de valoare `payment_amount` (monedă `payment_type`, fallback `RON`). Filtrele `location_id` și `segment_id` se aplică membrului; `service_id`/`service_type` exclud evenimentele. În `GET /api/reports/financial`, `receivables.invoiced/paid/outstanding` includ obligațiile și plățile confirmate de eveniment, iar `receivables.by_type.{service,event}.{invoiced,paid,outstanding}` dă defalcarea. `GET /api/reports/financial/receivables` adaugă rânduri de eveniment cu `obligation_type: event` (rândurile de serviciu au `obligation_type: service`), `obligation_id` = `event_occurrence_user.id`, `invoiced_at` = începutul ocurenței (baza aging-ului), `invoice_number` din pivot, `service_id: null`, `service_name` = `Eveniment <titlu> - <dată>`, `event_id`, `event_title`, `occurrence_id`; `member_id`, `from`, `to` (pe data ocurenței) se aplică. La `group_by=service`/`service_type`, defalcarea adaugă după rândurile de serviciu rânduri `obligation_type: event`, `service_type: event` (câte unul per eveniment cu `event_id`, `event_title`, `service_name` = `Eveniment <titlu>` la `group_by=service`; unul singur la `service_type`); `subscriptions` = numărul de participări. Toate rândurile de defalcare au `obligation_type`. Filtrul de segment din agregarea plăților include acum și plățile `event_occurrence_user` ale membrilor segmentului.

`POST /api/reports/financial/exports`, `GET /api/reports/exports/{id}` și `GET /api/reports/exports/{id}/download` necesită dreptul distinct `reports.export`. Exportul CSV sau XLSX este procesat asincron de jobul `GenerateReportExport`; starea și filtrele sunt păstrate în `report_exports`, iar fișierul este scris pe discul local în directorul tenantului. Generarea nu produce plăți, chitanțe sau notificări.

Segmentele salvate sunt administrate prin `GET/POST/PUT/DELETE /api/segments` și evaluate prin `GET /api/segments/{segment}/members`. Citirea cere `segments.view` sau `segments.manage`, iar modificarea cere `segments.manage`. `Segment` păstrează în tabela `segments` criterii JSON precum activ/inactiv, filială, tip de plan, expirat sau expirare în N zile. `SegmentService::members()` este interfața reutilizabilă de selecție a membrilor pentru rapoarte, anunțuri și campanii și aplică întotdeauna organizația segmentului. Nu sunt trimise automat anunțuri, campanii, SMS-uri sau notificări la evaluarea unui segment.

Migrarea `2026_08_06_000003_create_reporting_layer.php` creează `segments` și `report_exports` și extinde `payments` cu `bank_reference` și `reconciled_at`. Drepturile noi sunt adăugate de `DatabaseSeeder`.

## Dashboard operational

Dashboard-ul este un sumar read-only pentru prima pagina ERP. Endpoint-ul este `GET /api/dashboard` si accepta filtrele optionale `from`, `to` si `group_by=day|month`; implicit foloseste ultimele 30 de zile si grupare lunara. Accesul este permis pentru utilizatori cu `dashboard.view`, `reports.view` sau `reports.manage`.

Raspunsul include KPI-uri (`active_members`, `flagged_services`, `total_revenue`, `active_locations`), venit pe perioada, distributie status membri, activitate pe perioada si indicatori pentru automatizari. Datele sunt calculate tenant-safe din `users`, `locations`, `payments`, `services`, pivotul `service_user`, `audit_logs` si `articles`, folosind intotdeauna `organization_id` din utilizatorul autentificat.

Endpoint-ul nu produce side effects: nu creeaza plati, nu trimite SMS-uri/notificari, nu porneste joburi si nu modifica statusuri. Implementarea este in `app/Dashboard/Http/Controllers/Api/DashboardController.php`, `app/Dashboard/Services/DashboardService.php`, `routes/dashboard.php` si fisierele OpenAPI din `app/Dashboard/OpenApi`.

## Check-in rapid la receptie

API-ul ofera un flux operational pentru receptie peste membrii si aparitiile de eveniment existente. `GET /api/check-ins/occurrences/current` listeaza toate aparitiile programate pentru ziua curenta, astfel incat operatorul poate alege clasa chiar daca membrul ajunge mai devreme sau intarzie. Cu `mine=1` lista se restrange la aparitiile evenimentelor unde utilizatorul autentificat este instructor (selectorul „antrenamentul de acum” al instructorului); fara parametru comportamentul ramane neschimbat (receptia vede tot). `POST /api/check-ins/search` cauta un membru dupa cod, telefon, email sau nume/prenume si poate primi `occurrence_id` pentru verdict contextual.

Cautarea (`CheckInService::search()`): o potrivire exacta pe `user_code`/`phone`/`email` (scanare card) castiga imediat. Altfel query-ul e impartit in cuvinte si fiecare cuvant trebuie sa apara (LIKE) in `first_name`, `last_name`, `user_code`, `phone` sau `email` — deci "Ion Popescu" si "Popescu Ion" dau acelasi rezultat (fara `CONCAT`, compatibil sqlite/mysql). Un singur rezultat → verdictul normal. Mai multe rezultate → `verdict`/`reason` = `multiple_matches`, `member_found=false`, `member=null` si `candidates` (max 20, ordonati dupa nume: `id`, `first_name`, `last_name`, `user_code`, `phone`, `email`, `active`) plus `candidates_truncated` daca exista peste 20. Operatorul alege un candidat retrimitand cautarea cu `user_id` (optional in request), care returneaza direct verdictul acelui membru; un `user_id` din alta organizatie da `not_found` (scope-ul `User`). `POST /api/check-ins/confirm` marcheaza prezenta pentru o aparitie concreta. `GET /api/check-ins/recent` (`CheckInService::recent()`, `limit` optional, plafonat la 10) intoarce ultimele check-in-uri (randuri `event_occurrence_user` cu status `attended`), descrescator dupa `registered_at`: `user_id`, `first_name`, `last_name`, `user_code`, `occurrence_id`, `event_title`, `registered_at`. Interogarea porneste din `User` (scope organizatie + locatie) si se limiteaza la aparitiile vizibile prin scope-ul `EventOccurrence`.

Endpoint-urile cer bearer auth si dreptul `checkins.manage` sau `event_participants.manage`. Exceptia explicita peste un verdict invalid foloseste `allow_override=true` si cere dreptul suplimentar `checkins.override`.

Implementarea principala este in `app/CheckIns/Http/Controllers/Api/CheckInController.php`, request-urile din `app/CheckIns/Http/Requests`, `app/CheckIns/Http/Resources/CheckInResource.php` si `app/CheckIns/Services/CheckInService.php`; rutele sunt in `routes/event.php`. Drepturile sunt seeduite in `database/seeders/DatabaseSeeder.php`.

Check-in-ul legat de o clasa reutilizeaza pivotul `event_occurrence_user` si salveaza participantul cu status `attended`. Daca evenimentul cere grupuri de servicii, consumul (cate o intrare per grup, serviciul nelimitat dintr-un grup castiga) trece prin `ServiceLifecycleService::consumeEventAccess()` in aceeasi tranzactie cu atasarea participantului. Cand refuzul vine din servicii (`reason=missing_required_service`), raspunsul de cautare include `missing_service_groups` (indecsii grupurilor din `occurrence.event.service_groups` neindeplinite); campul e mereu prezent, `[]` in rest. Refuzul de la `confirm` fara override ramane un 422 cu `errors.access`. Cand operatorul foloseste `allow_override=true` peste un acces invalid, prezenta se marcheaza ca exceptie (`event_occurrence_user.access_override = true`, expus ca `access_override` pe participant; acelasi marker il scrie adaugarea fortata de participanti cu `force: true`) si nu se consuma intrare dintr-un abonament lipsa sau neeligibil. Raspunsul include membrul gasit, verdictul (`allowed`, `override_allowed`, `refused`, `requires_payment`, `document_expired`, `already_present`, `not_found`), abonamentul activ, serviciile eligibile, motivul refuzului, clasa si ultimul check-in relevant.

`CheckInService::verdict()`/`confirm()` folosesc `app/Events/Services/EventParticipantService.php` pentru eligibilitate (serviciu activ), capacitate maxima si semnalul `requires_payment` — aceleasi metode centrale folosite si de `EventParticipantController` pentru adaugarea participantilor. Spre deosebire de `store`/`bulkStore` (unde `requires_payment` e doar informativ), la check-in `requires_payment` ramane un motiv de blocare: verdictul devine `requires_payment` si `access_allowed=false` daca evenimentul cere plata. Conceptul de "deja prezent" ramane specific check-in-ului: doar un rand pivot existent cu status `attended` blocheaza (un participant cu status `registered` poate fi in continuare confirmat prezent), spre deosebire de `store`/`bulkStore`, unde orice rand pivot existent (indiferent de status) e considerat duplicat si blocheaza adaugarea.

Datele sunt tenant-safe prin scope-urile modelelor `User` si `EventOccurrence`, iar cautarea membrilor pastreaza si filtrarea de locatie aplicata pe `User`. Check-in-urile acceptate si refuzate scriu audit/business activity cu tipurile `checkin.accepted` si `checkin.refused` in `audit_logs`.

Prezenta in bloc pe o aparitie (`app/CheckIns/Services/OccurrenceAttendanceService.php`, `OccurrenceAttendanceController`, aceleasi drepturi `checkins.manage`/`event_participants.manage`):

- `GET /api/event-occurrences/{occurrence}/roster`: participantii aparitiei ∪ membrii `registered`/`attended` la ultimele N aparitii necancelate anterioare ale aceluiasi eveniment (`config/checkins.php` → `roster_recent_occurrences`, implicit 8) ∪ membrii tuturor grupelor de antrenament adresate de eveniment (`event_training_group` → `training_group_user`), fara duplicate, ordonati dupa nume. Fiecare rand: `user {id, first_name, last_name, user_code, current_grade}`, `participant_status`, `access_override` (participare fortata: override la check-in/prezenta sau adaugare cu `force`; UI-ul o marcheaza "Fortat"), `verdict` (`allowed`/`refused`/`requires_payment`/`document_expired`/`already_present`), `access_allowed`, `reason`, `missing_service_groups`. Participantii `registered`/`no_show` sunt `allowed` (accesul s-a consumat la inscriere). Numar constant de query-uri (eligibilitate din `activeServices` incarcat, documente expirate si grade curente in cate un query).
- `POST /api/event-occurrences/{occurrence}/attendance` (`RecordAttendanceRequest`): `{attended: int[], absent?: int[], allow_override?: int[] ⊂ attended}`. Pentru `attended`: neinscris → `CheckInService::confirm()` (eligibilitate, consum acces, override); `registered`/`no_show` → `attended` fara consum; `cancelled` → verificare eligibilitate/capacitate, apoi `attended` fara consum (daca refuzul e trecut cu `allow_override`, pivotul primeste `access_override = true` si raspunsul `reason: override_allowed`); deja `attended` → `already_present` (idempotent). `absent`: `registered`/`attended` → `no_show`, fara restituire. Fiecare membru are tranzactia lui cu `lockForUpdate` pe aparitie; un refuz nu le anuleaza pe celelalte. Raspuns per membru `{user_id, result: attended|no_show|refused|already_present|skipped, reason?, missing_service_groups?}`. `allow_override` nevid fara `checkins.override` → 403; aparitie `cancelled` → 400; acelasi membru in ambele liste → 422. Audit: `checkin.accepted`/`checkin.refused`/`checkin.no_show` cu `source=attendance`.

## Note servicii gratuite si assignment-uri

Assignment-urile din `service_user` pastreaza statusul lifecycle si legatura de plata prin `activation_payment_id`. La sincronizarea serviciilor unui utilizator, codul trebuie sa detaseze doar serviciile eliminate si sa actualizeze pivot-ul existent pentru serviciile pastrate, altfel se pierde istoricul si plata asociata.

`POST /api/service-assignments/{assignment}/activate` accepta `payment_id` optional: serviciile cu pret mai mare de 0 necesita o plata cu status explicit `confirmed`, din aceeasi organizatie si legata exact de assignment prin `model_type=service_user` si `model_id`; simpla completare a `paid_at` nu confirma plata. Serviciile gratuite pot fi activate fara plata. La atasare noua, serviciile gratuite intra direct in `active` sau `reserved` daca data de start este in viitor; serviciile platite raman `pending`.

Pentru platile cash, confirmarea, numarul chitantei si activarea assignment-ului sunt salvate atomic. Pentru card si transfer bancar, acelasi flux ruleaza la callback-ul confirmat. Activarea seteaza `status`, `start_date`, `expires_at`, `activated_at` si `activation_payment_id` prin `ServiceLifecycleService`; notificarea si auditul `service.activated` sunt emise numai dupa commit. Callback-urile confirmate duplicate sunt idempotente si nu repeta aceste efecte.

`service_history` din `UserResource` trebuie sa expuna statusul lifecycle real din pivot (`pending`, `active`, `expired`, `suspended`, `consumed`, `reserved`) impreuna cu campurile de audit ale assignment-ului. Nu recalcula istoricul doar din `start_date` si `expires_at`.

## Consimțăminte și cereri GDPR

Modulul Users include un registru append-only pentru consimțăminte și un workflow complet pentru drepturile persoanei vizate. Fiecare acord sau retragere creează un rând nou în `consent_records`; rândurile existente nu se actualizează și nu se șterg. Evenimentul păstrează organizația și utilizatorul, scopul, canalul, versiunea politicii, valoarea `granted`, timestamp-ul efectiv, sursa și actorul. `User::consentsTo()` folosește cel mai recent eveniment pentru combinația `notifications` + canal. Migrarea `2026_08_09_000001_create_gdpr_layer.php` importă snapshot-urile JSON istorice din `users.notification_consents` cu sursa `legacy_migration`.

Endpoint-uri self-service, disponibile oricărui utilizator autentificat:

- `GET /api/me/privacy/data` întoarce profilul propriu și istoricul consimțămintelor;
- `POST /api/me/privacy/exports` creează o cerere și pune în coadă exportul propriu;
- `PATCH /api/me/privacy/rectification` rectifică numele, telefonul sau e-mailul propriu; schimbarea e-mailului (valoare diferită de cea curentă, case-insensitive) cere `current_password` corect, altfel `422` pe `current_password`. Aceeași regulă se aplică și pe `PATCH /api/users/{self}/privacy/rectification` (operatorul își schimbă propriul e-mail prin ruta administrativă; SEC-006);
- `POST /api/me/privacy/consents` adaugă un eveniment de acord sau retragere;
- `POST /api/me/privacy/erasure-requests` înregistrează o cerere de ștergere;
- `GET /api/privacy/exports/{export}` întoarce statusul și, pentru un export gata și neexpirat, linkul temporar semnat;
- `GET /api/privacy/exports/{export}/download` descarcă fișierul privat numai cu semnătură validă, înainte de expirare și pentru persoana vizată sau un operator autorizat.

Endpoint-uri administrative:

- `GET /api/users/{user}/privacy/data` și `POST /api/users/{user}/privacy/exports` cer dreptul `gdpr.export`;
- `PATCH /api/users/{user}/privacy/rectification`, `POST /api/users/{user}/privacy/consents`, `POST /api/users/{user}/privacy/erasure-requests` și `POST /api/privacy/requests/{gdprRequest}/process` cer dreptul `gdpr.process`;
- toate verifică explicit că utilizatorul, cererea sau exportul aparține organizației operatorului; accesul cross-tenant răspunde cu 404.
- rectificarea administrativă, consimțământul administrativ, cererea de ștergere și procesarea ștergerii pentru un utilizator cu drepturi pe care operatorul nu le are răspund `403` (vezi „Privilege escalation guard”; SEC-005).

Răspunsul rectificării conține doar profilul (`id`, `user_code`, `first_name`, `last_name`, `phone`, `email`, `active`, `created_at`, `updated_at`), nu modelul brut (fără `push_token`, `notification_consents`). La orice schimbare de e-mail — prin rectificare GDPR sau prin `PATCH /api/users|clients|administrators/{user}` — se pune în coadă `App\Users\Mail\EmailChangedMail` către adresa **veche**, ca titularul să afle de o posibilă preluare a contului (audit de securitate 2026-11-29; teste în `tests/Feature/SecurityHardeningTest.php`).

`GeneratePersonalDataExport` procesează asincron exportul și scrie JSON-ul în storage-ul privat, sub `gdpr/{organization_id}/{export_id}.json`. Interogarea persoanei folosește simultan `organization_id` și `user_id`, iar plățile sunt filtrate din nou după organizație. Exportul nu include `provider_payload` sau actorul intern al consimțământului. După generare, `gdpr_exports` primește statusul `ready`, calea și o expirare la 24 de ore. Jobul nu trimite notificări, SMS-uri, nu creează plăți și nu modifică înregistrări financiare.

Procesarea unei cereri de ștergere este implementată de `GdprErasureService` (politica `gdpr-retention-v2`) și **șterge fizic** rândul din `users`. Înainte de ștergere: reîmprospătează snapshot-ul plăților clientului/adminului (`PaymentSnapshotService::refreshForUser` — nume, prenume, e-mail client, descriere serviciu/eveniment, număr factură/bon, nume admin), golește `provider_payload` pe plățile clientului, șterge valorile custom (polimorfice, fără FK) și fișierele documentelor din storage, anonimizează `email_logs` și `audit_logs` (inclusiv rândurile cu `model_type = User`). Plățile/chitanțele rămân intacte, cu numele și e-mailul păstrate pe baza obligației legale de retenție financiară. Ștergerea se face cu `deleteQuietly()`, ca auditul de model să nu re-salveze datele personale. Restul referințelor se rezolvă prin FK: cascade pentru tokenuri, grupuri, locații, `service_user`, `event_occurrence_user`, documente, grade, consimțăminte etc.; `SET NULL` pentru `payments.admin_id`/`client_user_id`, `articles.created_by`, `segments.created_by`, `report_exports.requested_by`, `campaigns.created_by`, `audit_logs.changed_by`, `gdpr_requests.*`. `gdpr_requests.execution_proof` păstrează doar politica, momentul și categoriile de acțiuni executate, iar `subject_fingerprint` rămâne ca dovadă. `DELETE /api/users|clients|administrators/{user}` pornește același workflow; după 204 utilizatorul nu mai apare în liste și `GET` pe el întoarce 404. Conturile anonimizate de versiunea anterioară (`deleted+<hash>@invalid.local`) rămân în baza de date; pot fi șterse din nou prin același endpoint.

Documentele membrilor folosesc tabela `user_documents`, storage privat pe disk-ul `local`, rute sub `/api/users/{user}/documents` si drepturile `user-documents.view`, `user-documents.upload`, `user-documents.delete`. Upload/replace valideaza MIME/extensie si limita de 10 MB si ruleaza scanarea antivirus configurabila prin `CLAMAV_BINARY`. Download-ul se face prin URL temporar semnat si bearer token, iar upload/download/replace/delete sunt auditate.

Tabelele principale sunt `consent_records`, `gdpr_requests` și `gdpr_exports`, împreună cu tabelele clasificate de workflow: `article_user_receipts`, `custom_field_values`, `user_documents`, `notification_deliveries`, `audit_logs`, `payments`, `personal_access_tokens`, `group_user`, `location_user` și `users`. Implementarea se află în `GdprController`, `GeneratePersonalDataExport`, `GdprErasureService`, modelele GDPR din `app/Users/Models`, `routes/user.php` și fișierele `app/Users/OpenApi`. `LogsModelChanges` exclude explicit CNP, parole, tokenuri, payload-uri și secrete din snapshot-urile de audit.

## Setare parolă la creare user și "forgot password"

La crearea unui user (`POST /api/users`, `/api/clients`, `/api/administrators` — toate rulează prin `UserController::store()`), API-ul trimite e-mailul „cont creat” **doar dacă organizația are opțiunea `organizations.send_user_created_email = true`** (coloană boolean, implicit `false`, migrația `2026_11_29_000002_add_send_user_created_email_to_organizations.php`; nu e mass-assignable și nu există endpoint HTTP pentru ea — o setează operatorul platformei cu `php artisan organization:user-created-email {organization} --enable|--disable`, fără opțiune afișează valoarea curentă). E-mailul se trimite după commit și doar dacă userul are e-mail, indiferent dacă administratorul a completat deja o parolă. Conținutul folosește șablonul `account.created` (contul a fost creat la organizația X, își poate seta parola), iar `{{setup_url}}` este un link spre formularul de „forgot password” din UI, cu e-mailul precompletat: `{origine organizație}/forgot-password?email=...`. La crearea userului **nu se mai generează token**: userul cere din acel formular un link de resetare (`POST /api/password/forgot`) și își setează parola prin fluxul obișnuit de resetare.

Există și un flux public de recuperare a parolei pentru useri existenți care au uitat parola:

- `POST /api/password/forgot` — primește `email` și `organization_id`, caută userul activ pe acea combinație (la fel ca `login`, pentru dezambiguizare multi-tenant) și, dacă există, trimite același tip de e-mail. Răspunde cu un mesaj generic identic indiferent dacă userul a fost găsit, ca să nu permită enumerarea conturilor.
- `POST /api/password/reset` — primește `email`, `organization_id`, `token` și noua parolă (validată cu `PasswordPolicy`, aleasă după dreptul userului țintă: `administrator` sau `operator`), consumă tokenul și schimbă parola.

Ambele rute sunt publice (fără `auth.bearer`) și throttled cu limiter-ul dedicat `password-reset` (per IP + organizație + e-mail pe minut și per IP pe oră), separat de `login`, în `routes/user.php`, lângă `/login`. Cererile de resetare nu mai consumă bugetul de login al contului (SEC-003, audit 2026-11-30).

Mecanism de token, separat de brokerul standard Laravel (`password_reset_tokens` e cheiat pe `email`, iar aici e-mailul se poate repeta între organizații, deci nu e sigur pentru multi-tenant):

- Tabela `password_setup_tokens` (migrația `2026_09_01_000000_create_password_setup_tokens_table.php`) leagă tokenul de `user_id`, nu de e-mail.
- `PasswordSetupTokenService` generează un token random de 64 caractere, îl stochează hashuit (sha256, ca la `PersonalAccessToken`), invalidează orice token neconsumat anterior al aceluiași user, și îl expiră după `config('security.tokens.password_setup_expiration_minutes')` (env `PASSWORD_SETUP_TOKEN_EXPIRATION_MINUTES`, implicit 1440 minute = 24h).
- Tokenul este single-use: la reset reușit se marchează `used_at` și nu mai poate fi refolosit.
- Schimbarea parolei declanșează hook-ul existent din `User::booted()`, care șterge toate `accessTokens` ale userului — sesiunile vechi sunt revocate automat.

E-mailul (`App\Users\Mail\PasswordSetupMail`, cu view `resources/views/emails/users/password-setup.blade.php`) este trimis direct prin `Mail`, **fără** să treacă prin sistemul generic `NotificationRequested` → `NotificationDelivery`. Motivul: acela e condiționat de consimțământul userului pe canalul `mail`, gândit pentru notificări opționale (activare cotizație etc.), iar setarea/resetarea parolei este un e-mail tranzacțional obligatoriu — fără el userul nu se poate autentifica deloc (parola e nullable la creare).

Linkul din e-mail duce spre UI, nu spre acest API, și este construit din URL-ul propriu al organizației, nu dintr-o singură valoare globală: `rtrim($user->organization?->url ?: config('app.frontend_url'), '/') . '/set-password?token=...&email=...'` pentru e-mailul de resetare; e-mailul „cont creat” folosește aceeași origine, cu `/forgot-password?email=...`. Fiecare organizație are acum o coloană `url` (migrația `2026_09_01_000002_add_url_to_organizations_table.php`, nullable, în `Fillable` pe `Organization`) — pentru că `sifu-ui` e servit pe origini diferite per organizație, iar link-ul trimis unui user trebuie să deschidă exact origine-a organizației lui, nu un singur domeniu implicit. Frontend-ul își rezolvă organizația curentă apelând `GET /api/organizations/by-url` cu propria origine, la fiecare încărcare de pagină neautentificată — nu mai printr-un fișier static (`sifu-ui/public/json/organizations.json`, eliminat). `frontend_url` din `config/app.php` (env `FRONTEND_URL`, implicit cade pe `APP_URL`) rămâne doar fallback, folosit când organizația nu are încă `url` completat. Singurul loc unde se setează în prezent `organizations.url` este comanda `artisan create:organisation --url=...` (opțiune nouă, opțională, validată cu regula `url`); nu există endpoint HTTP de creare/editare organizații. Coloana `url` este normalizată automat la salvare (hook `Organization::booted()`, `static::saving`): orice `/` final este tăiat, ca să nu existe ambiguitate între forma stocată și cea căutată.

`GET /api/organizations/slug/{slug}` (`OrganizationController::showBySlug`) și `GET /api/organizations/by-url` (`OrganizationController::showByUrl`) expun ambele `url`, la fel ca restul câmpurilor publice ale organizației (`web`, `email`, etc.), prin `OrganizationResource` comun.

Cod relevant:

- `app/Users/Http/Controllers/Api/UserController.php` (`store()` → `sendPasswordSetupEmail()`)
- `app/Users/Http/Controllers/Api/PasswordResetController.php`
- `app/Users/Http/Controllers/Api/OrganizationController.php` (`showBySlug()`, `showByUrl()`)
- `app/Users/Http/Resources/OrganizationResource.php`
- `app/Users/Http/Requests/ForgotPasswordRequest.php`, `app/Users/Http/Requests/ResetPasswordRequest.php`
- `app/Users/Services/PasswordSetupTokenService.php`
- `app/Users/Models/PasswordSetupToken.php`, `app/Users/Models/Organization.php`
- `app/Users/Mail/PasswordSetupMail.php`
- `app/Console/Commands/CreateOrganizationAdmin.php`
- `app/Users/OpenApi/PasswordResetApiEndpoints.php`
- `tests/Feature/PasswordResetTest.php`, plus `test_creating_user_sends_password_setup_email` în `tests/Feature/UserCrudTest.php`, `tests/Feature/OrganizationLookupTest.php`, `tests/Feature/CreateOrganizationAdminCommandTest.php`

Observații:

- `.env`/`.env.example` conțin `FRONTEND_URL` și `PASSWORD_SETUP_TOKEN_EXPIRATION_MINUTES`; valoarea din `.env` local e doar un placeholder egal cu `APP_URL`, folosit acum doar ca fallback pentru organizațiile fără `url` propriu.

## Setări SMTP per organizație (`smtp_settings`)

Fiecare organizație poate avea propria configurație de server de ieșire pentru e-mail (tabela `smtp_settings`), folosită în locul mailerului implicit din `.env` (`MAIL_*`) când există și e activă.

CRUD complet, tip „singleton" (o singură înregistrare per organizație, fără `{id}` în URL, la fel ca `/api/me`):

- `GET /api/smtp-settings` — citește setările organizației curente (drept `smtp_settings.view`); `404` dacă nu sunt configurate.
- `POST /api/smtp-settings` — creează setările (drept `smtp_settings.manage`); `422` dacă organizația are deja o configurație (folosește update în loc).
- `PUT`/`PATCH /api/smtp-settings` — actualizează (drept `smtp_settings.manage`); un `password` gol/omis păstrează parola existentă, nu o șterge.
- `DELETE /api/smtp-settings` — șterge configurația (drept `smtp_settings.manage`); organizația revine automat la mailerul implicit al sistemului.

Validare anti-SSRF (audit de securitate 2026-11-29, `App\Users\Support\SmtpHostGuard`): `host` nu poate fi `localhost`/`*.local`/`*.internal` și nici un IP (literal sau rezolvat prin DNS, A și AAAA) privat, loopback, link-local sau rezervat → `422` pe `host`; `port` doar `25`, `465`, `587`, `2525` → `422` pe `port`. Verificarea se reface în `OrganizationMailerService::mailerNameFor()` la momentul trimiterii (protecție la DNS rebinding); dacă eșuează, se loghează un warning și se folosește mailerul sistemului. `SMTP_ALLOW_PRIVATE_HOSTS=true` dezactivează verificarea, doar pentru dezvoltare locală.

Câmpuri: `host`, `port`, `username`, `password` (criptat în DB cu cast Eloquent `encrypted`, niciodată expus în JSON — resursa expune doar `has_password`, un boolean), `encryption` (`tls`/`ssl`/`null`), `from_address`, `from_name`, `active`. Modelul folosește `organization_id` unic (o singură configurație per organizație) și moștenește scoping-ul standard prin `BelongsToAuthenticatedOrganization`/`SetsOrganizationFromAuthenticatedUser`, deci accesul e izolat per tenant ca la restul resurselor organization-scoped.

Folosire efectivă la trimiterea de e-mailuri: `App\Users\Services\OrganizationMailerService::mailerNameFor(Organization $organization)` înregistrează la runtime (`config(['mail.mailers.organization_{id}' => ...])`) un mailer Laravel dinamic de tip `smtp` construit din `smtp_settings`, doar dacă înregistrarea există, e `active`, și are `host`/`from_address` completate și modulul `smtp-settings` nu e dezactivat pentru organizație (`organization_disabled_modules`); altfel întoarce `null` și apelantul cade pe mailerul implicit din `config('mail.default')`. Sunt cablate două puncte de trimitere:

- `App\Users\Mail\PasswordSetupMail::build()` — apelează `OrganizationMailerService::apply()`, care setează `->mailer(...)` și `->from(...)` pe Mailable înainte de trimitere/queue. Configurarea mailerului rulează din nou de fiecare dată când jobul de queue procesează efectiv mail-ul (în `build()`), nu doar la momentul dispatch-ului — necesar pentru că un worker de queue pornește într-un proces nou, care nu moștenește `config()` setat la runtime în procesul HTTP original.
- `App\Notifications\Services\NotificationSender::mail()` (canalul `mail` din pipeline-ul generic de notificări) — alege mailerul organizației userului destinatar în același fel, cu fallback la `config('mail.default')`.

Cod relevant:

- `app/Users/Models/SmtpSetting.php`, `database/migrations/2026_09_01_000001_create_smtp_settings_table.php`
- `app/Users/Http/Controllers/Api/SmtpSettingController.php`, `Http/Requests/StoreSmtpSettingRequest.php`, `Http/Requests/UpdateSmtpSettingRequest.php`, `Http/Resources/SmtpSettingResource.php`
- `app/Users/Services/OrganizationMailerService.php`
- `app/Users/OpenApi/SmtpSettingApiEndpoints.php`, `app/Users/OpenApi/SmtpSettingSchemas.php`
- `tests/Feature/SmtpSettingCrudTest.php`, plus mailer-wiring tests în `tests/Feature/PasswordResetTest.php`

Observații:

- Drepturile `smtp_settings.view`/`smtp_settings.manage` sunt seedate în `DatabaseSeeder`; grupul `manager` primește doar `smtp_settings.view`.
- SMS-urile (canalul `sms`) nu sunt afectate — folosesc în continuare `SmsPortalService`/`config/services.php`, nu `smtp_settings`.

## Module (zone) dezactivate per organizație

Operatorul platformei poate dezactiva complet o zonă pentru o organizație. Opțiunea are prioritate maximă față de drepturile din grupuri: chiar dacă un grup are dreptul, acesta nu se aplică.

- Stocare: tabelul `organization_disabled_modules` (`organization_id`, `module`, unic pe pereche; model `OrganizationDisabledModule`, relația `Organization::disabledModules()`). Fallback păstrat: `config/organization-access.php` → `disabled_right_groups.{organization_id}`. Lista efectivă este reuniunea celor două (`OrganizationAccessService::disabledModulesForOrganization()`, citită din DB o dată per request, serviciul fiind `scoped`).
- Module valide: cheile din `config('organization-access.right_groups')` (`users`, `user-documents`, `groups`, `rights`, `locations`, `services`, `articles`, `events`, `payments`, `custom-fields`, `grades`, `campaigns`, `checkins`, `dashboard`, `reports`, `segments`, `gdpr`, `smtp-settings`, `email-templates`). Fiecare modul se mapează pe pattern-uri de drepturi (ex. `user-documents` → `user-documents.*`).
- Efecte când modulul e dezactivat:
  - drepturile modulului dispar din `GET /api/rights`, `GET /api/rights/{id}` (404), `GET /api/groups*`, `GET /api/users/{id}`, `GET /api/me`; nu pot fi atribuite unui grup (422 pe `right_ids`); `User::hasRight/hasAnyRight` le refuză, deci rutele `right:*` dau 403;
  - middleware-ul `module:<modul>` (`RequireModule`) blochează și rutele fără drept, cu 403 `{"message":"Module disabled.","module":"<modul>"}`: `/users/{user}/documents*` și `/me/documents*` (`user-documents`), `/me/grades` (`grades`), `/me/events` (`events`), `/me/services` (`services`);
  - `GET /api/me` întoarce `data.disabled_modules: string[]`, ca UI-ul să ascundă meniurile, tab-urile și drepturile implicite.
- Administrare (doar CLI, administratorii organizației nu o pot schimba): `php artisan organization:modules:set {organization} --disable=user-documents --enable=grades`. Fără opțiuni, comanda doar listează modulele dezactivate și active. Validează modulele, scrie în `audit_logs` (`organization.modules.updated`) când se schimbă ceva. Datele zonei (ex. documentele încărcate) nu se șterg, iar la reactivare totul revine.
- Teste: `tests/Feature/OrganizationDisabledModulesTest.php`, `tests/Feature/OrganizationAccessConfigTest.php`.

## Abonamente și limite pentru organizații

Pachetele comerciale sunt stocate în `organization_plans`: Start (30 EUR/lună, 50 membri activi, 1 locație, 30 apariții/lună, 1 administrator), Plus (60 EUR, 150 membri, 3 locații, 100 apariții/lună, 2 administratori), Pro (100 EUR, 500 membri, 10 locații, apariții și administratori nelimitați). Prețurile sunt informative; această funcționalitate nu facturează, nu încasează și nu expiră abonamente.

`organizations.plan_id` selectează pachetul, implicit Start pentru organizațiile noi și cele existente. `organization_limit_overrides` conține excepții unice pe organizație și `resource` (`members`, `locations`, `events`, `administrators`). Lipsa excepției înseamnă moștenire; `value=NULL` înseamnă nelimitat; zero blochează consumul. Excepțiile au prioritate față de pachet. Modificările DB sunt citite la cererea următoare, fără cache persistent. Modificarea unui pachet afectează toate organizațiile care îl folosesc, exceptând limitele personalizate.

Membrii sunt conturile active fără drepturi atribuite în afară de `profile.view`; administratorii sunt conturile active cu alte drepturi atribuite prin grupurile organizației, inclusiv drepturi temporar dezactivate prin `OrganizationAccessService`. Proprietarul contează ca administrator, un utilizator se numără o singură dată și conturile inactive nu consumă locuri. Ruta `/clients` sau `/administrators` nu determină clasificarea: drepturile grupurilor o determină. Toate locațiile existente se numără, inclusiv cele invizibile operatorului; modelul nu are arhivare. Consumul este întotdeauna agregat pentru întreaga organizație.

Aparițiile `scheduled` și `completed` se numără lunar după `occurrence_date`; `cancelled` nu consumă. Luna implicită este cea curentă în fusul aplicației (UTC în configurația actuală). Sunt numărate aparițiile deja generate, inclusiv cele viitoare din fereastra existentă de două luni; nu se rezervă capacitate pentru întreaga durată a seriilor recurente. Regenerarea verifică diferența netă, păstrând istoricul existent. Crearea sau modificarea manuală este atomică pe toate lunile afectate.

### API și autorizare

- `GET /api/organization/subscription?month=YYYY-MM`: pachet, preț, limite efective și sursa lor (`plan`/`override`), consum, disponibil, depășiri și blocaje ale generatorului de recurențe.
- `POST /api/organization/subscription/check`: primește `resource`, `quantity` (întreg pozitiv) și `month` obligatoriu pentru evenimente; întoarce `allowed` și detaliile consumului proiectat. Este doar o verificare comercială, fără rezervare și fără acordarea dreptului de a efectua operația.

Ambele endpoint-uri folosesc bearer auth și dreptul `organization_subscription.view`; organizația este exclusiv cea a utilizatorului autentificat. Dreptul este adăugat la migrare grupurilor care au deja drepturi administrative și inclus în bootstrap/seedere. Nu există endpoint HTTP de schimbare a pachetului sau limitelor. Datele abonamentului nu sunt adăugate în endpoint-urile publice de identificare a organizației.

Preflight-ul negativ răspunde HTTP 200 cu `data.allowed=false`. Operațiile efective care cresc consumul peste limită răspund HTTP 409 cu `message` în română, `code=organization_limit_exceeded`, `resource`, `limit`, `used`, `requested`, `projected`, `period` (YYYY-MM pentru evenimente, null în rest). Autentificarea folosește 401, lipsa dreptului 403, validarea 422. Operațiile existente peste limită pot fi citite, reduse sau modificate fără creșterea resursei depășite; nu se șterg automat date.

Implementarea este în `OrganizationSubscriptionService`, `OrganizationSubscriptionController`, Form Requests și `OrganizationSubscriptionResource`, cu rute în `routes/user.php`. `EnforceOrganizationLimits` aplică serviciul tranzacțional pe scrierile din users/clients/administrators, groups, locations, events/event-occurrences. Catalogul global de drepturi nu mai poate fi modificat prin API (vezi „Groups and Rights”), deci nu mai există scrieri care să verifice toate organizațiile. Verificarea consumului final și scrierea se fac în aceeași tranzacție, după blocarea organizației; orice depășire anulează și asocierile/auditul scrierii. E-mailul de configurare a parolei este programat după commit, pentru a nu trimite acces pentru un cont refuzat. Validarea group_ids la creare/update verifică organizația.

Generatorul `EventOccurrenceGeneratorService` reutilizează același serviciu, inclusiv la apelare din job. `ExtendRecurringEventOccurrences` extinde seriile în ordinea ID-urilor. Dacă o serie nu încape integral, extinderea ei este anulată, cursorul și aparițiile rămân intacte, iar jobul continuă cu celelalte serii. Tabela `organization_event_limit_blocks` păstrează blocajul per eveniment; API-ul îl expune și jobul îl jurnalizează numai când detaliile se schimbă. Următoarea execuție reîncearcă. Succesul, modificarea acceptată sau dezactivarea/ștergerea evenimentului elimină blocajul. Blocarea nu trimite notificări și nu creează plăți.

### Configurare operațională

```bash
php artisan organization:subscription:show 12 --month=2026-09
php artisan organization:subscription:set 12 --plan=plus
php artisan organization:subscription:set 12 --members=200 --locations=4
php artisan organization:subscription:set 12 --administrators=unlimited
php artisan organization:subscription:set 12 --reset=members
php artisan organization:subscription:set 12 --reset-all
```

Schimbarea pachetului păstrează excepțiile. `--reset` este repetabil; `--reset-all` elimină toate excepțiile. Nu combina setarea și resetarea aceleiași resurse. Valorile CLI sunt întregi între 0 și 2147483647 sau `unlimited`. `create:organisation --plan=plus` selectează pachetul la creare; implicit este Start. CLI-ul scrie `organization.subscription.updated` în `audit_logs`, cu valorile anterioare/noi. Modificările SQL directe nu produc automat audit sau validare de aplicație.

Exemple SQL (într-o tranzacție, după blocarea organizației) pentru administrare directă:

```sql
START TRANSACTION;
SELECT id FROM organizations WHERE id = 12 FOR UPDATE;
UPDATE organizations SET plan_id = (SELECT id FROM organization_plans WHERE code = 'plus'), updated_at = CURRENT_TIMESTAMP WHERE id = 12;
DELETE FROM organization_limit_overrides WHERE organization_id = 12 AND resource = 'members';
INSERT INTO organization_limit_overrides (organization_id, resource, value, created_at, updated_at)
VALUES (12, 'members', 200, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
COMMIT;
```

Pentru nelimitat folosește SQL `NULL`; pentru revenire la moștenire șterge doar rândul excepției. La modificarea unui pachet global, blochează în ordine crescătoare organizațiile care îl folosesc înainte de actualizarea pachetului. Folosește întregi nenegativi și nu șterge pachetul Start: este implicitul organizațiilor noi. Modificările SQL concurente trebuie să respecte aceleași blocări ca serviciul/CLI-ul.

Migrarea `2026_09_11_000001_create_organization_subscriptions.php` creează și inițializează tabelele, atribuie Start și adaugă dreptul fără ștergerea datelor existente. La deploy rulează migrările înainte să servești noul cod și repornește workerii. Verifică organizațiile deja peste limite cu comanda `show` și ajustează pachetul/excepțiile după nevoie. Testele funcționale sunt în `OrganizationSubscriptionTest`; Swagger documentează endpoint-urile și contractul 409.

## Organizație demo

`php artisan demo:reset` creează sau resetează organizația demonstrativă. În configurația Docker actuală: `docker compose exec -T app-sifu php artisan demo:reset`. Comanda este exclusiv CLI, fără endpoint sau drept API nou; nu rulează automat în scheduler.

- La prima rulare creează `Club Demo`, slug `demo`, cu planul `pro` și `organizations.is_demo = true`. Resetarea selectează exclusiv marcajul `is_demo`, nu numele sau slug-ul; refuză fără ștergeri un conflict cu o organizație nemarcată ori existența mai multor organizații demo.
- Autentificare: `demo@club.com` / `password`, împreună cu ID-ul organizației demo în `POST /api/login`. ID-ul organizației și al administratorului se păstrează. Referința internă `organizations.demo_admin_user_id` permite restabilirea contului chiar dacă vizitatorii îi modifică e-mailul, parola, starea sau grupurile; dacă acel cont a fost șters, este recreat. Cele două câmpuri interne nu sunt mass-assignable prin API.
- Administratorul este reactivat și readăugat în grupul admin la fiecare reset. Tokenurile bearer existente ale acestui cont se păstrează la reset; modificările normale de parolă prin API continuă să revoce sesiunile. Membrii suplimentari sunt șterși și recreați.
- Setul demonstrativ conține 10 utilizatori inclusiv administratorul, 2 locații, 4 servicii, 6 assignment-uri activate, 8 plăți, 3 evenimente cu câte 3 ocurențe, 6 check-in-uri, 3 articole (`published`, `draft`, `expired`), 4 definiții de câmpuri personalizate cu 9 valori, 3 SMS-uri, 3 livrări de notificări, 3 campanii și 3 segmente. Fiecare secțiune cerută rămâne sub plafonul de 10; dashboard-ul și rapoartele se calculează din aceste date. Numele și valorile sunt fixe, datele calendaristice sunt relative la ziua resetării, iar ID-urile datelor recreate pot varia.
- `DemoOrganizationResetService` șterge datele tenantului într-o tranzacție, inclusiv rândurile soft-deleted, istoricul de audit, pivoturile și datele suplimentare adăugate de vizitatori: documente, grade, exporturi, cereri GDPR, preferințe, dispozitive push, SMTP și limite personalizate. Fișierele private ale documentelor/exporturilor sunt șterse după commit, iar cache-ul definițiilor custom este invalidat. Grupurile sunt păstrate; grupurile de bază sunt asigurate cu nume `demo-{organization_id}-{admin|manager|staff}`, deoarece numele grupurilor sunt global unice. Planul revine la `pro`.
- `DemoOrganizationSeeder` este apelat doar prin serviciul de reset. Activările folosesc `ServiceLifecycleService::activate(..., notify: false)`: validarea plății și auditul de activare rămân active, notificarea de activare este omisă explicit. Fluxurile obișnuite păstrează implicit `notify: true`. Mesajele demo sunt inserate direct în starea `sent`; campaniile sunt deja `sent`, astfel încât nu sunt preluate de scheduler. Utilizatorii demo nu au consimțăminte de notificare, numere de telefon sau tokenuri push. Seed-ul nu trimite mesaje, nu apelează provideri și nu creează joburi de livrare.
- Un lock de cache serializează resetările concurente. Erorile din ștergere sau seed anulează tranzacția. Catalogul comun `ApplicationRights` este reutilizat de bootstrap-ul administratorului, `DatabaseSeeder` și demo pentru aceleași drepturi.

Fișiere principale: `app/Console/Commands/ResetDemoOrganization.php`, `app/Users/Services/DemoOrganizationResetService.php`, `database/seeders/DemoOrganizationSeeder.php`, `database/seeders/ApplicationRights.php`, migrația `2026_09_11_000002_add_demo_identity_to_organizations.php`. Teste: `tests/Feature/DemoOrganizationResetTest.php`.

## Cluburi Qwan Ki Do (provizionare în masă)

`php artisan qwankido:create-clubs <fisier.csv>` creează câte o organizație pentru fiecare rând din CSV-ul exportat din formularul de înscriere. Lista nu este păstrată în repository. Opțiuni: `--password=qwankido` (implicit, minim 8 caractere), `--plan=pro` (implicit).

- CSV: coloanele `Nume`, `Club`, `E-mail`, `Domeniu` sunt obligatorii; antetul este comparat fără majuscule și diacritice, coloanele suplimentare (ex. `Timestamp`) sunt ignorate, separatorul `,` sau `;` este detectat din antet, BOM-ul UTF-8 și rândurile goale sunt ignorate. O coloană lipsă sau un fișier inexistent opresc comanda fără nicio scriere.
- Normalizare: spațiile multiple sunt comprimate; e-mailul este scris cu litere mici și fără spații; slug-ul vine din `Domeniu` (fără `http(s)://`, cale și sufixul `.sifu.ro`, apoi `Str::slug`), iar `url = https://{slug}.sifu.ro`. `Nume` este interpretat cu numele de familie primul („Hutanu Elena Emanuella” → prenume „Elena Emanuella”, nume „Hutanu”); un singur cuvânt devine prenume, cu numele „-”; un nume scris integral cu majuscule este convertit în Title Case. Numele clubului se păstrează așa cum a fost scris.
- Pentru fiecare club: organizația cu planul ales; grupurile `{slug}-admin` (toate drepturile din `ApplicationRights`, fără `rights.manage`) și `{slug}-user` (`profile.view`); administratorul activ, membru în grupul admin; grupul de locații „Qwan Ki Do” cu o filială „Filiala {club}” atribuită administratorului; gradele Qwan Ki Do, create în ordinea progresiei (deci ordinea după ID este ordinea gradelor, tabela `grades` neavând câmp de ordine): „Centura albă”, „Cap galben 1–4”, „Cap alb 1–4”, „Cap roșu 1–4”, „Cap albastru 1–4”, „Centura neagră” (18 grade); serviciile (taxe) „Taxa anuala QKD” (170 RON, `membership`, 365 de zile) și „Taxa lunara” (200 RON, `membership`, 30 de zile), ambele cu `expiration_rule = duration`; categoriile de evenimente „Stagii” și „Antrenamente”; antrenamentele săptămânale din categoria „Antrenamente”, pe trei luni de la rulare, cu administratorul ca instructor: „Antrenament copii” (marți și joi 19:00–20:00) și „Antrenament adulți” (luni, miercuri și vineri 19:00–21:00); evenimentul „Stagiu” (o singură dată, sâmbătă 10:00–13:00, la aproximativ o lună de la rulare). Toate evenimentele au ocurențe generate prin `EventOccurrenceGeneratorService`. Valorile sunt definite în `QwanKiDoClubProvisioningService::services()` și `::trainings()`.
- Fiecare club este creat în propria tranzacție. Comanda este repetabilă: la un club deja provizionat nu se creează nimic altceva, dar sunt completate gradele, serviciile (după nume) și antrenamentele (după titlu, cu administratorul din CSV ca instructor) care lipsesc. Un element existent sau șters soft de club nu este atins, deci un club care și-a șters o taxă sau un antrenament nu îl primește înapoi. Rezultatul afișează ce s-a adăugat (ex. `already exists (missing added: 2 services, 2 trainings)`). Un rând invalid (e-mail invalid, slug gol, nume sau slug ocupat de altă organizație) este raportat cu numărul liniei din CSV, fără a opri restul (cod de ieșire `1`).
- `php artisan qwankido:delete-clubs <fisier.csv> [--force]` șterge, după confirmare, organizațiile corespunzătoare rândurilor din același CSV, cu toate datele lor (inclusiv rânduri soft-deleted, audit, grupuri, locații, grupuri de locații, categorii, tokenuri; fișierele private după commit). O organizație este considerată „a CSV-ului” doar dacă are slug-ul rândului **și** un utilizator cu e-mailul rândului; o organizație străină cu același slug nu este atinsă.

- `php artisan qwankido:add-event <fisier.csv> --title=... --date=YYYY-MM-DD [--category=Antrenamente] [--recurrence=once|weekly] [--days=tuesday,thursday] [--until=YYYY-MM-DD] [--start=18:00] [--end=19:30] [--description=...] [--max-participants=N]` adaugă același eveniment în fiecare club din CSV deja provizionat (aceeași potrivire slug + e-mail). Opțiunile sunt validate o singură dată, înainte de orice scriere (`weekly` cere `--days`; `--end` după `--start`; `--until` nu poate preceda `--date`). Categoria este căutată după nume în club și creată dacă lipsește; locația este filiala din grupul „Qwan Ki Do” (altfel prima locație), instructorul este administratorul din CSV. Pentru `once`, `end_date = start_date`; pentru `weekly` fără `--until`, ocurențele sunt generate pe fereastra rulantă standard. Un club care are deja un eveniment cu același titlu și aceeași dată de start este sărit, deci comanda este repetabilă; un club negăsit este raportat ca sărit.

- `php artisan qwankido:notify-clubs <fisier.csv> [--dry-run] [--force]` trimite (prin coadă, cu limitarea orară a emailurilor și SMTP-ul organizației, dacă există) administratorului fiecărui club din CSV deja provizionat (aceeași potrivire slug + e-mail) emailul „Contul clubului … în Sifu este gata” (`App\Users\Mail\QwanKiDoClubWelcomeMail`, tip `qwankido.club_welcome`): adresa clubului, e-mailul de login, butonul „Setează-ți parola” spre `{url}/forgot-password?email=…` (parola nu este inclusă în email) și ce a fost configurat (filiala, gradele, taxele, antrenamentele și stagiul, citite din `services()`/`trainings()`). Afișează destinatarii, apoi cere confirmare (`--force` o sare); `--dry-run` doar listează. Cluburile negăsite și rândurile duplicate sunt sărite. Comanda nu ține evidența trimiterilor: o nouă rulare retrimite emailul.

Fișiere principale: `app/Console/Commands/CreateQwanKiDoClubs.php`, `app/Console/Commands/DeleteQwanKiDoClubs.php`, `app/Console/Commands/AddQwanKiDoClubEvent.php`, `app/Console/Commands/NotifyQwanKiDoClubs.php`, `app/Users/Mail/QwanKiDoClubWelcomeMail.php`, `app/Users/Services/QwanKiDoClubProvisioningService.php`. Teste: `tests/Feature/QwanKiDoClubsCommandTest.php`.

## Șabloane email per organizație

`email_templates` stochează personalizări text simplu pentru `account.created`, `event.attached`, `payment.confirmed`, unice per organizație/tip. CRUD-ul `/api/email-templates` și catalogul `/api/email-templates/types` folosesc drepturile `email_templates.view`/`email_templates.manage`. Lipsa/ștergerea unei personalizări folosește conținutul implicit din `EmailTemplateService`. Emailul de cont nou (trimis doar când organizația are `send_user_created_email`) acceptă personalizare și păstrează linkul spre formularul forgot-password; resetarea parolei rămâne neschimbată. Noile înscrieri registered/attended (inclusiv bulk, viitoare și check-in) și plățile confirmate emit notificări exclusiv mail cu consimțământ. Plata atașează chitanța PDF. `NotificationRequested` se emite după commit, iar cheia plății/înscrierii împiedică duplicatele de livrare. SMTP-ul organizației este rezolvat la trimitere. Resetarea demo șterge personalizările. Rutele, payload-urile, variabilele, fallback-ul și instalarea drepturilor sunt documentate în [ghidul UI](email-templates-ui.md).

### Aspect și formatare email

Toate emailurile (cont nou, resetare parolă, notificări pe canalul `mail`) folosesc layout-ul `resources/views/emails/layouts/base.blade.php`, aliniat cu tema din `sifu-ui` (header `#172f3b` cu accent `#c4a064`, butoane `#237c68`, fundal `#f5f8f5`, font Segoe UI). Header-ul afișează numele organizației; footer-ul afișează numele, adresa/telefonul/emailul și site-ul (`web`, altfel `url`) organizației, plus nota de mesaj automat. Corpul text al șabloanelor se escapează și se transformă în paragrafe cu linkuri clickabile (`App\Notifications\Mail\EmailFormatter::bodyToHtml`); `account.created` primește în plus buton „Setează-ți parola”. Notificările se trimit multipart (HTML `emails.template` + text `emails.template-text`). Valorile din payload cu cheia `date` sau terminate în `_at` care sunt date ISO (`Y-m-d`, `Y-m-d\TH:i:s…`) sunt afișate `dd.mm.yyyy` sau `dd.mm.yyyy, HH:mm` (ora de perete, fără conversie de fus orar), atât în șabloanele per organizație, cât și în textele din `config/notifications.php` (ex. `{{starts_at}}`, `:expires_at`).
