# Performance Findings — Sifu (sifu-api + sifu-ui)

Audit date: 2026-11-30 · Mode: read-only · Companion to
[security-findings.md](security-findings.md).

Evidence types:

- **Measured** — query counts and timings captured with `DB::enableQueryLog()` in
  throw-away PHPUnit probes (SQLite in-memory, scratch copy of the repository), or
  bundle sizes from a production `vite build` in a scratch copy. SQLite timings are
  only indicative; query **counts** are reliable.
- **Static** — conclusions from reading code, migrations and configuration.

No `EXPLAIN` / `EXPLAIN ANALYZE` was run: there is no populated MySQL dataset in
this environment (the previous audit reports < 600 rows per table in the dev
database), so plans would not represent production. Where index work is
recommended, verify with `EXPLAIN ANALYZE` on a production-sized copy first.

This audit builds on `docs/database-performance-audit.md` (same date). Items fixed
there (LocationAccessScope round trip, `whereDateIndexed`, composite indexes,
token `last_used_at` throttling, duplicate counts) were spot-checked and are not
repeated. Open items F8–F10 of that document are referenced where relevant.

---

## Summary table

| ID | Title | Priority | Evidence | Component |
|---|---|---|---|---|
| PERF-001 | N+1 with writes in bulk participant registration; unbounded input | **High** | Measured | API — events |
| PERF-002 | Lifecycle "refresh" writes during read paths (`User::activeServices()`) | Medium | Static + measured (part of PERF-001) | API — services |
| PERF-003 | Synchronous ZIP of all financial PDFs in one request; PDFs re-rendered per download | Medium | Static | API — reporting |
| PERF-004 | Leading-wildcard `LIKE` over five columns for member search | Medium | Static | API — users |
| PERF-005 | Single 1.41 MB JS bundle, no code splitting, all locales eager | Medium | Measured | UI — build |
| PERF-006 | No request cancellation; race-prone list loading; 2,380-line component | Medium | Static | UI — data fetching |
| PERF-007 | Heavy list payloads (~1.2 KB per member row) | Low | Measured | API — users |
| PERF-008 | Rights resolved from the database on every check, not memoized | Low | Static | API — authorization |
| PERF-009 | One `expensive` limiter shared by all report endpoints and public lookups | Low | Static | API — rate limiting |
| PERF-010 | Unbounded growth of tokens, exports and logs tables/files | Low | Static | API — data lifecycle |
| PERF-011 | Database-backed cache, queue and limiter on shared hosting | Low | Static | API — infrastructure |
| PERF-012 | OFFSET pagination with COUNT on growing tables | Low | Static | API — lists |

What is in good shape (measured): `GET /api/users?per_page=100` executes a
**constant 12 queries** with 11 or 51 users (no N+1); list endpoints eager-load and use
`whenLoaded()`; batch jobs use `chunkById`; scheduled tasks use `withoutOverlapping`.

---

## PERF-001 — N+1 with writes in bulk participant registration

- **Priority:** High · **Effort:** M
- **Files:** `app/Events/Http/Controllers/Api/EventParticipantController.php:253-353` (`bulkStore` loop at `:280`);
  `app/Events/Services/EventEligibilityService.php:17-36, 110-127`;
  `app/Users/Models/User.php:135-140`;
  `app/Events/Http/Requests/BulkAddEventParticipantsRequest.php` (`user_ids` has no `max`).

**Current implementation.** For every user in `user_ids` the controller calls
`isEligible()` and `isInTrainingGroups()`. Each call reloads the event
(`freshEvent()`), its training groups, and calls `$user->activeServices()`, whose
relation method first loads all assignments and calls
`ServiceLifecycleService::refresh()` on each (one `SELECT` per assignment plus a
possible `UPDATE`).

**Measured.**

| Users in request | Queries | Time (SQLite) |
|---|---|---|
| 10 | 191 | 64 ms |
| 40 | 701 | 160 ms |

≈ 17 queries per user, linear. With MySQL latency (0.3–1 ms per round trip on
shared hosting) a 500-member bulk add would issue ~8,500 queries and run for
several seconds inside a transaction.

**Identified bottleneck.** Per-row eligibility lookups and write-on-read refreshes.

**Recommended optimization.**
1. Load the event with `serviceRequirements` and `trainingGroups` once.
2. Compute active service IDs for all users in one query using
   `ServiceLifecycleService::constrainToEffectivelyActive()` (already used by list
   filters): `service_user` rows for `whereIn(user_id)` grouped in PHP.
3. Compute training-group membership with one `whereIn` on `training_group_user`.
4. Add `max:200` (or a product-defined limit) to `user_ids`.
5. Add a query-count regression test (pattern exists in `tests/Feature/QueryPerformanceTest.php`).

**Expected impact.** 191 → ~10 queries for 10 users; constant in the number of users.

**Trade-offs.** Eligibility evaluated from the effective-status SQL instead of
refreshed rows; must reuse the same definition to avoid divergence (see PERF-002).

---

## PERF-002 — Lifecycle refresh writes during read paths

- **Priority:** Medium · **Effort:** M
- **Files:** `app/Users/Models/User.php:135-140`; `app/Service/Services/ServiceLifecycleService.php:134-153`;
  callers `app/Events/Services/EventEligibilityService.php:112,125`, `app/CheckIns/Services/CheckInService.php:231-232`.

**Current implementation.** Calling `$user->activeServices()` on a persisted user
iterates all assignments and may `UPDATE` their status before returning the relation.
Reads therefore issue writes, take row locks, and scale with assignment history.

**Impact.** Extra latency on check-in and participant endpoints; write contention on
`service_user` during busy check-in periods; surprising side effects in GET requests.

**Recommended optimization.** Treat status as derived: query with
`constrainToEffectivelyActive()` for reads and keep persisted status transitions in
the scheduled job (`DispatchServiceLifecycleNotifications` already runs daily) and in
explicit commands (activate/suspend/consume).

**Trade-offs.** Stored `status` may lag until the job runs; all readers must use the
derived predicate.

---

## PERF-003 — Synchronous financial ZIP export and repeated PDF rendering

- **Priority:** Medium · **Effort:** M
- **Files:** `app/Reporting/Services/FinancialDocumentReportService.php:74-96, 98-118`;
  `app/Service/Services/InvoiceDocumentRenderer.php`, `app/Payments/Services/ReceiptService.php:16`.

**Current implementation.** `GET /reports/financial-documents/download` renders every
receipt, invoice (PDF + XML) and payment note of the selected period with Dompdf inside
the HTTP request, writes a ZIP in `sys_get_temp_dir()`, and streams it. Single
document downloads re-render the PDF each time.

**Impact.** Dompdf typically needs 50–300 ms and several MB per page; a month with
a few hundred documents exceeds PHP `max_execution_time`/memory on shared hosting and
blocks a PHP worker for the whole duration.

**Recommended optimization.** Queue the ZIP like `ReportExport` (status + signed
download); persist issued invoices/receipts once (they are legally immutable) and
serve the stored file.

**Trade-offs.** Storage use; regeneration needed if templates change (version the file).

---

## PERF-004 — Leading-wildcard `LIKE` across five columns

- **Priority:** Medium · **Effort:** S–M
- **Files:** `app/Users/Http/Controllers/Api/UserController.php:113-123` (list search),
  `:67-71` (user-code search). Open item F8 of `database-performance-audit.md`.

**Current implementation.** `first_name/last_name/email/phone/user_code LIKE '%term%'`
combined with `OR`. No B-tree index can be used; each search scans all users of the
organization and evaluates the location scope subqueries for each row.

**Impact.** Acceptable for a few thousand members per tenant; degrades linearly and is
triggered on each keystroke-debounced search in `MembersView`.

**Recommended optimization.** Prefix search (`term%`) on `user_code`, `phone`, `email`;
a MySQL `FULLTEXT` index or a normalized generated `search_text` column for names;
minimum search length of 2–3 characters. Measure with `EXPLAIN ANALYZE` on production
volume before choosing.

**Trade-offs.** Prefix search changes matching semantics; FULLTEXT adds write cost and
needs stop-word/min-length tuning.

---

## PERF-005 — Single 1.41 MB JavaScript bundle

- **Priority:** Medium · **Effort:** M
- **Files:** `sifu-ui/vite.config.ts`; `sifu-ui/src/routes/AppRoutes.tsx`;
  `sifu-ui/src/components/erp/Content.tsx`; `sifu-ui/src/i18n/index.ts:3-6`.

**Measured (production build in scratch copy).**

| Asset | Size | Gzip |
|---|---|---|
| `index-*.js` | 1,408 kB | 390 kB |
| `index-*.css` | 65 kB | 12 kB |

Vite warns that the chunk exceeds 500 kB. There is no `React.lazy` or dynamic
`import()` in `src/`. `recharts` (dashboard/reports only) and all four locale files
(~270 kB raw JSON) are in the entry chunk.

**Impact.** Slower First Contentful Paint and Largest Contentful Paint on the login
page and on low-end front-desk devices; parse/compile time on mobile; every deploy
invalidates the single cached file.

**Recommended optimization.** Lazy-load ERP sections in `Content.tsx`
(`React.lazy` + `Suspense`), split `recharts` into its own chunk, load locale JSON on
demand (`i18next-resources-to-backend` or dynamic import), keep login/password pages
in the entry chunk. Target: entry chunk < 250 kB gzip.

**Trade-offs.** Small delay on first navigation to a section; needs a loading state.

---

## PERF-006 — No request cancellation; race-prone list loading

- **Priority:** Medium · **Effort:** M
- **Files:** `sifu-ui/src/api/apiClient.ts:4-23`; `sifu-ui/src/services/ErpApiService.ts:450-468`;
  `sifu-ui/src/components/erp/members/MembersView.tsx:739-771, 880-889` (2,380 lines).

**Current implementation.** No `AbortController` exists in `src/` (0 occurrences).
`fetchUsers` is re-run on every filter/page change; earlier responses can resolve after
later ones and overwrite state. Two transports (`apiClient` and
`ErpApiService.requestRaw`) duplicate headers/401 handling. The parent-search effect
uses a timeout and a `cancelled` flag (good) but the main list does not.

**Impact.** Wasted API calls, flicker and occasionally wrong lists when filtering
quickly; large component re-renders (React Compiler mitigates memoization, not
request races).

**Recommended optimization.** Accept an `AbortSignal` in `apiClient`/`ErpApiService`,
abort in effect cleanup, ignore `AbortError`; debounce text filters (300 ms); split
`MembersView` into list, form and tab modules; consider a query cache (e.g. TanStack
Query) for lists that are re-fetched after save.

**Trade-offs.** Refactor risk in the largest screen; no behavioral test runner exists in
the UI to protect it (add Vitest + Testing Library first).

---

## PERF-007 — Heavy list payloads

- **Priority:** Low · **Effort:** S
- **Files:** `app/Users/Http/Controllers/Api/UserController.php:402-421` (`userRelationsForResponse`);
  `app/Users/Http/Resources/UserResource.php:21-77`.

**Measured.** `GET /api/users?per_page=100` returned 64 kB for 51 members
(~1.2 kB per row) with minimal fixture data; real rows with several services, grades
and groups will be larger. Each row embeds `groups.rights`, `locations`,
`trainingGroups`, `activeServices`, `userGrades.grade`.

**Recommended optimization.** A slim list resource (id, names, code, status, active
service flag, grade name); load full relations only on `show`.

**Trade-offs.** UI list columns must be checked against the slimmer contract.

---

## PERF-008 — Rights resolved from the database on every check

- **Priority:** Low · **Effort:** S
- **Files:** `app/Users/Models/User.php:160-210`; `app/Events/Support/InstructorScope.php:24-31`;
  `app/Users/Support/PrivilegeGuard.php:27-32`.

**Current implementation.** `hasRight`, `hasAnyRight` and `rightNames` each run an
`EXISTS`/`SELECT` over `groups/group_rights`. A single request can call them several
times (middleware, instructor scope ×2, privilege guard, resource filters).

**Recommended optimization.** Memoize the effective right set per request (scoped
service or a property on the authenticated user), invalidated on group changes.

---

## PERF-009 — Shared `expensive` limiter

- **Priority:** Low · **Effort:** XS
- **Files:** `app/Users/Providers/AppServiceProvider.php:64-65`; `routes/reporting.php:9-29`; `routes/user.php:22-23`.

**Description.** One 10-requests/minute bucket per user covers every report endpoint
and exports; anonymous calls share it per IP (public organization lookup). A reports
screen that loads several reports, or a gym whose members share one NAT IP, will hit 429
(`CODE_REVIEW_FINDINGS.md` §4, still present). Not verified in a browser.

**Recommended optimization.** Named limiters per route family; a generous IP-based
limiter for public lookups; cache `by-url` results for a few minutes.

---

## PERF-010 — Unbounded growth of tokens, exports and logs

- **Priority:** Low · **Effort:** S
- **Files:** `routes/console.php` (no pruning tasks); `app/Users/Jobs/GeneratePersonalDataExport.php:35`.

**Description.** Expired `personal_access_tokens`, used `password_setup_tokens`,
expired GDPR/report export files, `email_logs`, `audit_logs` and `jobs`/`failed_jobs`
are never pruned. Index sizes and backup time grow indefinitely. Also a GDPR issue
(SEC-010).

**Recommended optimization.** `Prunable` models + `model:prune` daily; retention
policy agreed with the beneficiary for logs.

---

## PERF-011 — Database-backed cache, queue and limiter

- **Priority:** Low · **Effort:** S (configuration)
- **Files:** `config/cache.php:18`, `config/queue.php:16`, `.env.example` (`SESSION_DRIVER=database`).

**Description.** Rate limiting, cache locks (`withoutOverlapping`), the e-mail rate
limiter and the queue all write to MySQL. On shared hosting this is a pragmatic
choice; it adds write load and lock contention to the primary database.

**Recommended optimization.** Use Redis where the hosting allows it (cache + limiter
first); otherwise keep, but monitor `cache`/`jobs` table sizes and lock waits.

---

## PERF-012 — OFFSET pagination with COUNT

- **Priority:** Low · **Effort:** M
- **Files:** list endpoints using `paginate()` (e.g. `UserController::activity` `:504-526`); open item F10 of `database-performance-audit.md`.

**Description.** `LIMIT … OFFSET …` plus `COUNT(*)` degrades on deep pages of
`audit_logs`, `email_logs`, `sms_messages`.

**Recommended optimization.** `cursorPaginate()` for activity/log feeds where totals
are not needed.

---

## End-to-end request lifecycle — where time goes

| Stage | Observation | Largest lever |
|---|---|---|
| 1–2. UI interaction/state | Monolithic components; no cancellation (PERF-006) | Abort stale requests, debounce |
| 3. HTTP | 390 kB gzip initial JS (PERF-005); payloads ~1.2 kB/row (PERF-007) | Code splitting, slim resources |
| 4. Middleware | Token lookup by unique hash (indexed); `last_used_at` write ≤ 1/min; rights queried per check (PERF-008) | Memoize rights |
| 5. Controller/business | Bulk N+1 (PERF-001); write-on-read (PERF-002) | Batch eligibility |
| 6. Database | Wildcard search (PERF-004); OFFSET (PERF-012) | Search strategy |
| 7. Serialization | Full resources in lists; Dompdf in request (PERF-003) | Slim resources; queued/stored PDFs |
| 8–10. Response/render | Single bundle parse; large tables without virtualization (MembersView) | Lazy sections |

The highest return per hour of work: PERF-001 (bulk registration), PERF-005
(bundle splitting) and PERF-003 (queued financial ZIP).
