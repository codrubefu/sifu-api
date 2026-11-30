# Security & Performance Audit — Sifu ERP

| | |
|---|---|
| Date | 2026-11-30 |
| Scope | `sifu-api` (Laravel REST API) and `sifu-ui` (React + Vite SPA), plus their integration |
| Revisions | `sifu-api` `368ae8b`, `sifu-ui` `90f1c55` (branch `claude/tender-cerf-gzjdjn`) |
| Mode | Read-only. No application code, schema, configuration or dependency was changed in either repository. |
| Detailed documents | [security-findings.md](security-findings.md) · [performance-findings.md](performance-findings.md) · [remediation-roadmap.md](remediation-roadmap.md) · [audit-summary.md](audit-summary.md) |

---

## 1. Executive summary

**Overall security assessment: not acceptable for multi-tenant production until
SEC-001 is fixed.** The code base shows good security engineering in many places
(hashed and expiring tokens, privilege-escalation guards, HMAC-verified payment
callbacks, signed downloads, parameterized SQL, safe PDF rendering). However, one
structural defect breaks tenant isolation: route-model binding runs before the
custom bearer authentication, so the organization global scope is not applied when
models are resolved from URLs. A probe confirmed that an authenticated user of one
organization can read, modify and delete groups, locations, services, articles,
custom fields, training groups, event categories, grades and occurrences of other
organizations. The existing tests do not detect it because authentication state
persists between requests inside a test.

**Overall performance assessment: adequate for current volumes, with clear
hotspots.** List endpoints are free of N+1 (12 queries constant), and a previous
database audit already added indexes and removed redundant queries. Remaining
hotspots: bulk participant registration (~17 queries per user, measured), write-on-read
service status refresh, synchronous PDF/ZIP generation, wildcard search, and a single
1.41 MB JavaScript bundle without code splitting.

**Most important risks**

1. SEC-001 (Critical) — cross-tenant data access and modification.
2. SEC-002 (High) — outdated `laravel/framework` 13.7.0 and Symfony/Guzzle components with published advisories (mail header injection, signed-URL confusion, ReDoS).
3. SEC-003 (Medium) — any account, including administrators, can be locked out of login and password reset by an unauthenticated attacker.
4. SEC-004/005/006 (Medium) — in-tenant authorization gaps: unscoped member search, GDPR erasure of higher-privileged users, e-mail change without re-authentication.
5. PERF-001 (High) — bulk registration scales linearly in queries, with writes, and has no input cap.

**General architecture observations.** Clean modular layout (module → controller →
FormRequest → service → resource). Authorization is distributed: a route right
middleware, a model global scope that depends on ambient `Auth` state, and
per-controller ad-hoc checks. There is no Policy layer, so protection depends on each
controller remembering to check — the root cause of SEC-001's breadth.

---

## 2. Discovered architecture

| Aspect | Finding (source) |
|---|---|
| Frontend root | `sifu-ui/` — React 19.2, React Router 6.30, TypeScript ~5.9, Vite 8.2.2 with React Compiler (Babel plugin), Tailwind 4, i18next (ro/en/it/fr), Recharts (`package.json`, `vite.config.ts`) |
| Backend root | `sifu-api/` — Laravel 13.7.0 (lock), PHP ^8.3 (Docker `php:8.3-fpm`), L5-Swagger, Dompdf 3.1.6 (`composer.json`, `composer.lock`) |
| Database | MySQL 8.0 in Docker Compose; `config/database.php` default SQLite; tests use SQLite in-memory (`phpunit.xml`). Production engine/version not visible in the repo; deployment docs target Hostico/cPanel with `pdo_mysql`. |
| Authentication | Custom bearer tokens: `BearerTokenService` (80-char random, SHA-256 stored, expiry `BEARER_TOKEN_EXPIRATION_MINUTES`, default 7 days) and `AuthenticateBearerToken` middleware. No Sanctum/Passport/JWT. Only a `session` guard is configured (`config/auth.php`). Password setup/reset via a dedicated token broker (`PasswordSetupTokenService`). No MFA. |
| Authorization | Rights attached to groups (`right:a,b` middleware → `User::hasAnyRight`), organization-disabled rights/modules (`OrganizationAccessService`, `module:` middleware), tenant global scope (`BelongsToAuthenticatedOrganization`), location scope (`LocationAccessScope`), instructor scope (`InstructorScope`, `instructor.scope` middleware), privilege-escalation guard (`PrivilegeGuard`). No Policies/Gates. |
| Tenancy | Shared database, `organization_id` column; NULL = shared row, read-only for tenants (`guardSharedRow`). Organization selected at login by `organization_id`; the SPA resolves it from its own origin through public `GET /api/organizations/by-url`. |
| API structure | `routes/api.php` includes 12 module files (≈ 210 route definitions, excluding `/up` and `web.php`): users/GDPR/groups/locations/grades/documents, services and assignments, events/occurrences/participants/check-ins, articles, custom fields, SMS, payments (+ public signed callback), reporting/exports/segments, dashboard, campaigns/notifications, e-mail templates. Response envelopes: Laravel resources, paginated `data/links/meta`. No API versioning. |
| Queue | `database` driver; jobs for notifications, campaigns, GDPR/report exports, SMS; scheduler in `routes/console.php`; shared-hosting mode drains the queue from cron (`QUEUE_WORK_VIA_SCHEDULER`). |
| Cache | `database` store; used for the dummy password hash, custom-field definitions, limiter, scheduler locks. |
| Storage | `local` private disk (`storage/app/private`) for documents and exports; temporary signed URLs for downloads. |
| External integrations | SMSPortal (HTTP), organization SMTP (per-tenant transport, encrypted password), configurable HTTP push endpoint, payment provider callback (HMAC), optional ClamAV binary. |
| Deployment | `docker-compose.yml` (PHP-FPM, Nginx, MySQL, queue worker) for development; `deploy/hostico-cron.sh` and `deploy/laravel-queue.service` for production-like hosting; `public/.htaccess` (Apache). SPA: `public/app-config.json` points to `https://sifu-api.befu.ro/api`; no production hosting config for the SPA in the repo. |

---

## 3. Security findings (overview)

Full details, evidence, exploitation scenarios and fixes: [security-findings.md](security-findings.md).

| ID | Title | Severity | Status |
|---|---|---|---|
| SEC-001 | Cross-tenant read/write/delete through route-model binding | Critical | Confirmed (probe) |
| SEC-002 | Known-vulnerable framework and library versions | High | Confirmed (audit tools) |
| SEC-003 | Unauthenticated account lockout (shared login/reset limiter) | Medium | Confirmed (probe) |
| SEC-004 | Member search bypasses location/instructor scoping | Medium | Confirmed (code) |
| SEC-005 | GDPR erasure of higher-privileged users | Medium | Confirmed (code) |
| SEC-006 | Own e-mail change without re-authentication | Medium | Confirmed (code) |
| SEC-007 | Token + profile in `localStorage`, 7-day lifetime, no CSP | Medium | Potential |
| SEC-008 | Per-account login cap split by `organization_id` spelling | Low | Confirmed (probe) |
| SEC-009 | SMTP SSRF guard gaps | Low | Confirmed (code) |
| SEC-010 | Personal-data exports and tokens never purged | Low | Confirmed (code) |
| SEC-011 | `push_token` exposure; push-device takeover | Low | Confirmed (code) |
| SEC-012 | Antivirus fail-open; client-supplied extension | Low | Confirmed (code) |
| SEC-013 | Password policy weaker than documented | Low | Confirmed (code vs docs) |
| SEC-014 | Custom-field values for arbitrary entities | Low | Confirmed (code) |
| SEC-015 | Risky `.env.example` / entrypoint defaults | Low | Potential |
| SEC-016 | Docker Nginx reflects any Origin with credentials | Low | Potential |
| SEC-017 | Payment callback replay window | Low | Potential |
| SEC-018 | Post-login redirect + React Router advisory | Low | Potential |
| SEC-019 | Peer administrators can reset each other | Info | Potential (design) |
| SEC-020 | CORS credentials flag / origin typo | Info | Confirmed (config) |

**Status of earlier internal reports.** From `SECURITY_FINDINGS.md`: privilege
escalation via `group_ids`/rights, global-row modification, unbounded `per_page`,
public organization data exposure and GDPR export throttling are **fixed**. Still
open: e-mail change without re-authentication (now SEC-006), token lifetime,
reset-link lifetime, password minimums (SEC-013), antivirus fail-open (SEC-012),
callback replay (SEC-017). From `CODE_REVIEW_FINDINGS.md`: §1 lockout (SEC-003),
§2 e-mail bypass (SEC-006), §4 shared `expensive` limiter (PERF-009), §6 password
policy from requested groups (SEC-013), §7 SMTP gaps (SEC-009), §9 API docs default
(SEC-015) are **still present**.

### Frontend / backend integration

| Flow | Observation |
|---|---|
| Login | SPA resolves `organization_id` from its origin (`OrganizationConfigService`), posts credentials, stores bearer token in `localStorage` (`TOKEN_KEY`). |
| Token transmission | `Authorization: Bearer` header on every call (`apiHeaders`); no cookies; CSRF not applicable. CORS allows credentials although none are used (SEC-020). |
| Session expiry | Server: absolute expiry only (7 days). Client: on any 401, token removed (`apiClient`, `ErpApiService.requestRaw`); `AuthContext` clears the stored user on 401 from `/me`. No refresh tokens. |
| Logout | `POST /logout` revokes the current token server-side, then the client clears token and stored user (`ERPPage.handleLogout`). Other devices' tokens remain valid (no "log out everywhere" except password change). |
| Authorization in UI | `ProtectedRoute`/`Can` hide screens by rights; the API enforces rights on every route — correct division. The UI cannot compensate for SEC-001, which is server-side. |
| Error handling | Server messages shown to users through `extractErrorMessage`; validation details are field-level; no stack traces when `APP_DEBUG=false` (production value not verifiable). |
| Inconsistency | Frontend assumes records it receives belong to the user's organization; the API currently returns foreign records for direct IDs (SEC-001). |

---

## 4. Performance findings (overview)

Full details: [performance-findings.md](performance-findings.md).

| ID | Title | Priority | Evidence |
|---|---|---|---|
| PERF-001 | Bulk participant registration: ~17 queries/user (191 → 701 for 10 → 40 users), unbounded input | High | Measured |
| PERF-002 | Lifecycle refresh writes in read paths | Medium | Static + measured |
| PERF-003 | Synchronous ZIP of financial PDFs; repeated PDF rendering | Medium | Static |
| PERF-004 | Leading-wildcard `LIKE` across five columns | Medium | Static |
| PERF-005 | Single 1,408 kB (390 kB gzip) JS bundle, no code splitting | Medium | Measured |
| PERF-006 | No request cancellation; 2,380-line `MembersView` | Medium | Static |
| PERF-007 | ~1.2 kB per member row in lists | Low | Measured |
| PERF-008 | Rights checked against DB on every call | Low | Static |
| PERF-009 | One shared `expensive` limiter | Low | Static |
| PERF-010 | Unbounded growth of tokens/exports/logs | Low | Static |
| PERF-011 | DB-backed cache/queue/limiter | Low | Static |
| PERF-012 | OFFSET pagination with COUNT | Low | Static |

**End-to-end bottlenecks.** The largest user-perceived costs are the initial bundle
(PERF-005) and per-row server work in bulk operations (PERF-001). For
data-heavy screens, list payload size (PERF-007) and absent request cancellation
(PERF-006) matter more than SQL, which is already well indexed for list filters.

---

## 5. Architecture findings

1. **Authorization depends on ambient state and per-controller discipline.** The
   tenant scope reads `Auth::user()` at query time; route binding happens before
   authentication; some controllers re-check ownership, others do not. A Policy layer
   or an ownership trait applied by convention (and tested generically over all routes)
   would make isolation structural instead of remembered.
2. **Test harness masks request-level state bugs.** Feature tests share one
   application instance; authentication from a previous request leaks into the next.
   Security tests should reset guards (or refresh the application) per request.
3. **Custom authentication instead of a framework package.** The bearer implementation
   is sound but reimplements Sanctum behavior (abilities unused, no idle expiry, no
   per-device listing). Moving to Sanctum would also enable cookie-based SPA auth.
4. **Coupling.** The SPA derives the tenant from its origin and passes
   `organization_id` explicitly; the API must keep public organization lookup
   endpoints. Response shapes are consumed through two transports
   (`apiClient` and `ErpApiService.requestRaw`) with duplicated envelope and 401
   handling, plus legacy local-cache/seed state in `ERPPage`.
5. **Scalability limits.** Shared hosting with database-backed queue/cache/limiter,
   cron-driven queue draining, synchronous PDF generation, and Dompdf memory needs set
   the ceiling more than SQL does.
6. **Technical debt.** Very large UI components (`MembersView.tsx` 2,380 lines,
   `ReportsView.tsx` 845); no UI behavioral tests (`npm test` = typecheck + lint); no
   PHP static analysis; date-dependent tests failing as the calendar advances; prior
   audit documents in the repo root diverge from code (e.g. `UNCOMPROMISED_THRESHOLD`).
7. **Maintainability strengths.** Consistent module structure, FormRequests,
   resources, OpenAPI annotations, rich feature-test suite (421 tests), explicit
   service classes for workflows, clear documentation entry points.

---

## 6. Testing and verification

### Executed

| Command / action | Where | Result |
|---|---|---|
| `composer audit --locked` | `sifu-api` (lockfile only) | 56 advisories (1 critical — not applicable; ~16 high) |
| `npm audit --package-lock-only` | `sifu-ui` (lockfile only) | 14 advisories (4 high, 10 moderate) |
| `composer install` / `npm ci` | **scratch copy only** (`git archive` export outside the repos) | Success; repositories untouched |
| `php artisan test` (full suite) | scratch copy, SQLite in-memory | **413 passed, 6 failed, 2 skipped** (2,264 assertions). The 6 failures (`EventCrudTest` ×2, `EventParticipantBulkFutureTest` ×4) use hard-coded September 2026 dates that are now in the past. |
| Probe: cross-tenant binding (`GET/PATCH/DELETE`) | scratch copy | SEC-001 confirmed on 10 resource types |
| Probe: limiter lockout and key variants | scratch copy | SEC-003, SEC-008 confirmed |
| Probe: query counts and timings | scratch copy | PERF-001, PERF-007 measured; user lists constant at 12 queries |
| `php -r filter_var(...)` on edge IP ranges | local PHP 8.3.6 | SEC-009 ranges confirmed |
| `tsc -b`, `eslint .`, `vite build` | scratch copy of `sifu-ui` | Pass, pass, build OK; 1,408 kB JS; 0 source maps |
| Static review | both repos | Routes, middleware, controllers, requests, models, scopes, services, config, Docker/deploy files, SPA transport/auth/routing |

### Could not be executed (and why)

| Test | Reason |
|---|---|
| `EXPLAIN ANALYZE` on MySQL | No production-sized MySQL dataset available; dev data (< 600 rows/table per earlier audit) would give unrepresentative plans. |
| Load/concurrency tests, response-time SLOs | No staging environment; shared/production systems are out of scope. The opt-in MySQL concurrency test (`OrganizationSubscriptionMysqlTest`) needs an isolated MySQL server. |
| DAST (OWASP ZAP), browser Core Web Vitals (LCP/INP/CLS) | No deployed instance in scope; would require running against a live host. Bundle size measured instead. |
| Production configuration review (`.env`, Apache/cPanel, TLS, SPA headers/CSP) | Not in the repositories. |
| Secret scan of git history (`gitleaks`/`trufflehog`) | Tools not installed and installation is excluded by the audit rules; a filename-level history scan found only `.env.example`. |
| UI behavioral tests | No test runner exists in `sifu-ui`. |

### Missing coverage (recommended tests)

- **Security:** cross-tenant access for every bound route with a fresh guard per
  request; privilege tests for GDPR erasure; scope tests for user-code search;
  self e-mail change without password (all three routes); limiter tests proving
  that forgot-password traffic cannot block login; token expiry/revocation after
  logout on all devices; upload of mismatched extension/content; XSS payloads in
  names/titles rendered by the SPA (component tests).
- **Performance:** query-count assertions for bulk registration, check-in search,
  eligible participants and dashboard; pagination on 100k-row tables; memory for
  financial ZIP; bundle-size budget in CI; React Profiler checks on `MembersView`.

---

## 7. Prioritized remediation roadmap (summary)

Full plan with dependencies: [remediation-roadmap.md](remediation-roadmap.md).

- **P0 (3–5 days):** fix test isolation → authenticate before binding → generic
  ownership checks + route-wide 404 test → incident review of cross-tenant writes.
- **P1 (6–9 days):** dependency upgrades + CI audits; limiter split; GDPR/search/e-mail
  authorization fixes; batch eligibility in bulk registration.
- **P2 (3–4 weeks):** session hardening and CSP; retention jobs; password policy;
  SMTP guard; read-only status derivation; queued PDF ZIP; UI code splitting; UI test
  runner + request cancellation; search strategy.
- **P3 (1.5–2 weeks):** slim resources, rights memoization, configuration hygiene,
  callback replay protection, static analysis and secret scanning, deterministic tests.

---

## 8. Final recommendations (highest impact first)

1. **Authenticate before route-model binding and add a route-wide cross-tenant test**
   (SEC-001). Small code change, eliminates the critical risk.
2. **Upgrade Laravel/Symfony/Guzzle and front-end tooling, and gate CI on audits** (SEC-002).
3. **Separate and failure-only rate limiting for login and password reset** (SEC-003, SEC-008).
4. **Close in-tenant authorization gaps**: GDPR erasure guard, scoped user-code search,
   re-authentication for own e-mail changes (SEC-004/005/006).
5. **Batch eligibility in bulk participant registration and stop writing during reads**
   (PERF-001, PERF-002).
6. **Code-split the SPA** (PERF-005) and **queue financial ZIP exports** (PERF-003).
7. **Shorten token lifetime, add idle expiry and a CSP** (SEC-007).
8. **Purge expired personal-data exports and tokens** (SEC-010, PERF-010).
