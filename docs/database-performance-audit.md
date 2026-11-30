# Database & SQL Performance Audit

Date: 2026-11-30 · Scope: `sifu-api` (Laravel 13, PHP 8.3) · Engine: MySQL 8.0 (production/dev Docker `db`), SQLite in-memory for tests.

Evidence sources, kept apart throughout this document:

- **Measured**: query counts per request, captured with `DB::enableQueryLog()` in a temporary feature-test harness (SQLite, seeded with 5 and then 30 members, 4 occurrences per event, payments and assignments). These are round-trip counts, not timings.
- **Static**: conclusions from reading code, migrations and `SHOW INDEX` output.
- **Needs runtime verification**: anything about execution time or plan choice on real data volumes. The dev MySQL database holds fewer than 600 rows per table, so its plans (all `ref`/`rows=1`) say nothing about production behaviour. **No execution times are reported, because none were measured.**

## Executive Summary

Overall the data-access layer is in good shape:

- **No N+1 patterns were found.** Query counts were the same with 5 and with 30 members on all 25 profiled GET endpoints.
- API resources consistently use `whenLoaded()`, and controllers eager-load relations.
- Batch jobs (`SendExpiringServiceSms`, `DispatchServiceLifecycleNotifications`) already use `chunkById`.

The main costs were **fixed per-request overhead and missing indexes**:

1. `LocationAccessScope` (a global scope on `User`) ran a separate `SELECT location_id FROM location_user` before **every** `User` query, eager loads included: 2–4 extra round trips per request.
2. `whereDate()` wraps the column in `DATE()`, so MySQL cannot use an index on it. It was used in calendar, check-in, report, SMS and job filters.
3. Repeated identical aggregates within one request: the dashboard (member counts computed 2×, flagged services 2×), the financial report (8 separate `SUM`/`COUNT` queries over the same filtered payments set), and user lists (two identical `COUNT(*)` queries).
4. Every authenticated request issued an `UPDATE personal_access_tokens SET last_used_at`.
5. There were no composite indexes for the hottest filters: payments by organization/status/date, occurrences by organization/date, audit by organization/date, and pivot lookups by `user_id`.

All of the above are now fixed or mitigated (details below). Measured result: **every profiled endpoint makes 1–8 fewer queries**. For example, `/api/users` went from 17 to 12 queries and `/api/reports/financial` from 16 to 8. API responses are unchanged.

Highest-priority remaining recommendations:

1. Run the new index migration on a production-like dataset and confirm the plans with `EXPLAIN`.
2. Drop the indexes the new composites make redundant, after (1).
3. Decide on a search strategy for leading-wildcard `LIKE '%term%'` searches. This needs product approval.

## Findings

| # | Priority | Location | Problem | Status |
|---|---|---|---|---|
| F1 | High | `app/Users/Models/Scopes/LocationAccessScope.php` | Extra lookup query on every `User` query | **Fixed** |
| F2 | High | 24 call sites (see F2) | `whereDate()` disables index use | **Fixed** |
| F3 | High | `database/migrations/*` (payments, event_occurrences, audit_logs, users, pivots, service_user) | Missing composite indexes for hot filters | **Fixed** (migration added) |
| F4 | Medium | `app/Reporting/Services/FinancialReportService.php:34-60` | 8 aggregate queries over the same set; segment resolved 3–4× | **Fixed** |
| F5 | Medium | `app/Dashboard/Services/DashboardService.php:27-35, 87-103` | Duplicate member/flag counts; one `COUNT DISTINCT` per status | **Fixed** |
| F6 | Medium | `app/Users/Services/BearerTokenService.php:41-45` | One `UPDATE` per authenticated request | **Fixed** |
| F7 | Low | `app/Users/Http/Controllers/Api/UserController.php:106-126` | Same `COUNT(*)` executed twice on unfiltered lists | **Fixed** |
| F8 | Medium | user/event/service/article/… list controllers | Leading-wildcard `LIKE '%x%'` over 5 columns cannot use indexes | Open (needs approval) |
| F9 | Low | `payments`, `users`, `event_occurrences`, `location_user`, `group_user` | Indexes made redundant by the new composites | Open (verify first) |
| F10 | Low | list endpoints (`per_page` up to 500) | OFFSET pagination | Open (acceptable at current scale) |

### F1 — `LocationAccessScope` extra round trip (High)

- **Original**: `apply()` first ran `DB::table('location_user')->where('user_id', $authId)->pluck('location_id')`, then added `whereNotExists(...)->orWhereExists(... whereIn(location_id, <list>))`.
- **Problem**: global scopes run on every `User` query: lists, counts, `with('users')`, and route-model binding. Measured: the identical lookup ran 2–4× per request on most endpoints.
- **Optimization**: the whole rule is now expressed in SQL:
  `NOT EXISTS(caller has locations) OR NOT EXISTS(target has locations) OR EXISTS(target location IN (caller locations))`.
  The first subquery is uncorrelated, so MySQL evaluates it once. Semantics are identical: a caller without locations sees everyone, and a caller with locations sees shared-location users plus unassigned users. There is also no staleness risk, which a PHP-side memo would have introduced.
- **Impact**: −1 to −3 round trips per request on every endpoint that touches users. The subqueries are index-only lookups (`location_user(user_id, location_id)`, see F3).

### F2 — `whereDate()` prevents index use (High)

- **Original**: `->whereDate('occurrence_date', '>=', $from)`, compiled to `date(occurrence_date) >= ?` on MySQL. A function applied to the column prevents a range scan on any index containing it.
- **Optimization**: a new query-builder macro, `whereDateIndexed($column, [$operator,] $date)`, registered in `app/Users/Providers/AppServiceProvider.php`. It keeps the same semantics but compares the raw column against day boundaries (`=` becomes `>= day AND < day+1`; `<=` becomes `< day+1`; and so on). It works for both `DATE` and `DATETIME` columns.
- **Call sites switched** (24):
  - `EventOccurrenceController` (57, 58, 98, 99)
  - `EventController` (252, 257)
  - `EventParticipantController:380`
  - `CheckInService` (162, 220)
  - `OccurrenceAttendanceService:93`
  - `EventOccurrenceGeneratorService:39`
  - `AttendanceReportService` (46, 49)
  - `EventParticipationReportService` (33, 36)
  - `ServiceExpirationReportService` (84, 87)
  - `SmsMessageController` (39, 40)
  - `UserController` (190, 519, 520)
  - `SendExpiringServiceSms:26`
  - `DispatchServiceLifecycleNotifications:24`
- **Impact**: date-range filters can now use the existing and new `(…, occurrence_date)`, `(status, expires_at)` and `paid_at` indexes. This needs runtime verification on real volumes.

### F3 — Missing composite indexes (High)

Migration: `database/migrations/2026_12_02_000001_add_query_performance_indexes.php`. It is additive and idempotent (`Schema::hasIndex` guard), and `down()` drops exactly these indexes.

| Index | Query it serves | Column-order rationale | Write cost |
|---|---|---|---|
| `payments(organization_id, status, paid_at)` | Dashboard revenue, financial report: `org = ? AND status = 'confirmed' AND paid_at BETWEEN` | Equality columns first, range column last, so the range is scanned inside one org+status slice | Low: payments are written rarely |
| `payments(model_type, model_id)` | Payments of a payable (`service_user`/`event_occurrence_user`), receivables joins | `model_type` has low cardinality but is always filtered by equality; `model_id` then pinpoints the row | Low |
| `audit_logs(organization_id, created_at)` | Dashboard activity, audit list by date range | Equality, then range/ORDER BY | Medium: audit is write-heavy but append-only; one extra B-tree insert |
| `event_occurrences(organization_id, occurrence_date)` | Calendar and occurrence lists, check-in "today", reports | Equality, then range (enabled by F2) | Low |
| `users(organization_id, last_name, first_name)` | Default member list `ORDER BY last_name, first_name` within an org | Matches the WHERE + ORDER BY prefix, so it can avoid a filesort for unfiltered pages | Low |
| `location_user(user_id, location_id)` | `LocationAccessScope` subqueries (F1) | Lookup is by `user_id`; including `location_id` makes it covering (index-only) | Low |
| `group_user(user_id, group_id)` | Rights checks per request, `has('groups')` on lists | Same reasoning: covering lookup by user | Low |
| `service_user(status, expires_at)` | Expiry jobs, dashboard flagged services, expiration report | Equality on status, range on `expires_at` | Low |

### F4 — Financial report aggregates (Medium)

- **Original** (`FinancialReportService::aggregate`): separate `sum()`/`count()` calls for confirmed, refunded, count, service revenue, event revenue, bank total, bank reconciled and bank unreconciled. That is 8 queries applying the same filters, including `EXISTS` subqueries for service and segment filters.
- **Optimization**: one conditional-aggregate query (`COALESCE(SUM(CASE WHEN … THEN amount END), 0)`) produces all eight figures from a single pass. `segmentMemberIds()` is also memoized per public call. It used to run the segment lookup plus the member query 3–4× when `segment_id` was set.
- **Impact (measured)**: `/api/reports/financial` went from 16 to 8 queries. With `segment_id`, a further 4–6 queries are saved.

### F5 — Dashboard duplicates (Medium)

- **Original**: the active-member count was computed in `stats` and again in `memberStatus()`. `flaggedServices()` was computed for `stats` and again for `automations`. `memberStatus()` ran 2 user counts plus 2 `COUNT(DISTINCT)` queries.
- **Optimization**: one `GROUP BY active` query for both member counts, one `GROUP BY status` query for expired/suspended, and `flaggedServices` computed once and passed along.
- **Impact (measured)**: `/api/dashboard` went from 17 to 14 queries in total (including F1).

### F6 — Token `last_used_at` write per request (Medium)

- **Original**: `forceFill(['last_used_at' => now()])->save()` on every authenticated request. That is a write, a row lock and binlog traffic for every read request.
- **Optimization**: the column is now refreshed only when it is older than one minute. Expiry checks use `expires_at`, so authentication behaviour is unchanged. Only the "last used" bookkeeping is now accurate to about a minute.

### F7 — Double `COUNT(*)` on user lists (Low)

- **Original**: `scope_total = (clone $scoped)->count()`, followed by `paginate()`, which counts again. With no search or filters, both counts are identical. These counts carry the organization, location and instructor scopes plus right-based `EXISTS` subqueries.
- **Optimization**: `paginate(..., total: $scopeTotal)` when the request has no `search` and no validated filter keys. A filtered list still computes its own total.
- **Impact (measured)**: the default `/api/users`, `/api/clients` and `/api/administrators` loads make 1 fewer `COUNT` each.

### F8 — Leading-wildcard `LIKE` (Medium, open)

- `UserController::userList` searches `first_name`, `last_name`, `email`, `phone` and `user_code` with `LIKE '%term%'` (similar patterns exist in event, service, article, SMS and grade lists). A leading wildcard cannot use a B-tree index, so every search scans all of the organization's rows.
- At club scale (hundreds to low thousands of members per organization) this is acceptable. Options, if needed: prefix search (`term%`) on name/code, which changes matching behaviour; a MySQL `FULLTEXT` index; or a normalized search column. **All of these change search semantics, so they are not implemented and need approval.**

### F9 — Redundant indexes (Low, open)

These indexes are left-prefixes of a newer composite or unique index:

- `payments_organization_id_status_index(organization_id, status)` is a prefix of the new `(organization_id, status, paid_at)`.
- `users_organization_id_index(organization_id)` is a prefix of `users_organization_id_email_unique` and the new name index.
- `event_occurrences_organization_id_index(organization_id)` is a prefix of the new `(organization_id, occurrence_date)`.
- `location_user_user_id_foreign(user_id)` and `group_user_user_id_foreign(user_id)` are prefixes of the new `(user_id, …)` indexes.

Removing them saves write cost and storage. Some back foreign keys, though, and MySQL only allows dropping an FK index once another index can serve the constraint. **Drop them only after the new migration has run and the plans have been verified (F3), in a separate migration.**

### F10 — OFFSET pagination (Low, open)

Lists use `paginate()` (LIMIT/OFFSET, up to `per_page=500` on occurrences). Given per-organization data sizes, deep offsets are rare. Moving to cursor pagination would change the API contract (`meta.total`, page numbers) that the UI relies on, so it is not recommended now.

## Implemented Optimizations

Files modified:

- `app/Users/Models/Scopes/LocationAccessScope.php` — F1
- `app/Users/Providers/AppServiceProvider.php` — `whereDateIndexed` macro (F2)
- the 24 call sites listed in F2 — `whereDate` → `whereDateIndexed`
- `database/migrations/2026_12_02_000001_add_query_performance_indexes.php` — F3 (new)
- `app/Reporting/Services/FinancialReportService.php` — F4
- `app/Dashboard/Services/DashboardService.php` — F5
- `app/Users/Services/BearerTokenService.php` — F6
- `app/Users/Http/Controllers/Api/UserController.php` — F7 (plus import ordering by Pint)
- Docs: `docs/project-rules-agent.md` (rules for the macro, scope and aggregates) and `docs/functionality-explainer-agent.md`.

Indexes added: the eight listed in F3. Indexes removed: none.

Architectural changes: none. There is one new query-builder macro, no new dependencies, and no change to API response shapes. OpenAPI is unchanged because no contract changed.

## Verification

Tests:

- `tests/Feature/WhereDateIndexedMacroTest.php` (new): the macro returns the same rows as `whereDate()` for every operator, on `DATE` and `DATETIME` columns, with string and Carbon values. It also checks that the generated SQL does not wrap the column.
- `tests/Feature/QueryPerformanceTest.php` (new):
  - `LocationAccessScope` visibility for all three branches, and no standalone location lookup query.
  - User-list `meta.total`/`meta.scope_total` with and without filters, and a single `COUNT` when unfiltered.
  - Both tests were confirmed to **fail against the previous code** (4 lookups vs 0; 2 counts vs 1) while their visibility and total assertions passed there too, which shows the semantics are unchanged.
- `tests/Feature/FinancialReportingTest.php`: now also asserts `totals.refunded`, `totals.count` and `bank_reconciliation.total`, so every figure of the merged aggregate is covered.
- Targeted runs: Financial*, UserCrud, UserListFilters, Location*, Dashboard, BearerToken, CrossTenant, OrganizationAccess, Segmentation, Campaign, Events/Occurrences, Reports, CheckIn and Sms suites all pass.
- Full suite on the host (`php artisan test`, SQLite): 409 passed, 2 skipped, 10 failed. **The same 10 tests fail identically on a clean checkout of `HEAD` (0d370bb)**, so they are pre-existing and unrelated to this work:
  - `EventCrudTest` (2) and `EventParticipantBulkFutureTest` (4) hardcode October 2026 occurrence dates as "future" without pinning the clock (`Carbon::setTestNow`). Since 2026-11 they are in the past.
  - `UserDocumentTest` (2), `GdprWorkflowTest` (1) and `DemoOrganizationResetTest` (1) fail with `Permission denied` on `storage/framework/testing/disks/local/...`. That directory was created by the Docker container user and is not readable from the host. Run them in the container, or fix ownership.

Query counts (measured; SQLite test DB, 30 seeded members; counts were identical with 5 members, so nothing grows with data):

| Endpoint | Before | After |
|---|---|---|
| `GET /api/users?per_page=100` | 17 | 12 |
| `GET /api/users?search=…` | 17 | 13 |
| `GET /api/clients` | 16 | 11 |
| `GET /api/administrators` | 17 | 12 |
| `GET /api/events` | 12 | 10 |
| `GET /api/event-occurrences?date_from&date_to` | 12 | 9 |
| `GET /api/payments` | 8 | 6 |
| `GET /api/dashboard` | 17 | 14 |
| `GET /api/reports/financial` | 16 | 8 |
| `GET /api/reports/attendance` | 7 | 6 |
| `GET /api/reports/service-expirations` | 5 | 4 |
| `GET /api/services`, `/groups`, `/locations`, `/check-ins/recent` | 7–8 | 5–6 |
| `GET /api/me` | 7 | 6 |

Note: in the test harness, the authenticated user is already resolved when the token's user is loaded, so the "before" numbers include one scope lookup during authentication that a cold production request may not pay. The remaining savings apply in production unchanged.

EXPLAIN (dev MySQL 8.0, read-only; the new migration is **not** applied there): the plans for the scope subqueries show `ref`/`eq_ref` index lookups ("Using index") on `location_user`. All other plans are dominated by tiny table sizes (`rows=1`), so they cannot confirm or refute index choice. No migrations were run against the dev database, which also has an unrelated pending migration (`2026_12_01_000002_snapshot_payment_parties_and_allow_user_hard_delete`).

Known limitations:

- No timing measurements.
- Plan verification on real volumes is still outstanding.
- The 10 pre-existing failures above should be fixed separately (pin the clock in the two event tests; fix `storage/` ownership).

## Remaining Recommendations

1. **Apply and verify indexes** on a production-like copy: `php artisan migrate`, then `EXPLAIN` (or `EXPLAIN ANALYZE`) on:
   - the dashboard revenue query
   - `/api/event-occurrences?date_from&date_to`
   - `/api/users` default sort
   - the expiry job query

   Expected: range/ref on the new indexes and no filesort for the default user list. On large `audit_logs`, building the index online is fine on MySQL 8 (`ALGORITHM=INPLACE`), but schedule it off-peak.
2. **Drop the redundant indexes** in F9 in a follow-up migration, after (1).
3. **Search strategy** (F8): decide between prefix search, `FULLTEXT` or a search column, if member counts per organization grow into the tens of thousands.
4. **Slow-query log** in production (`long_query_time = 0.5`) for a week to catch report queries that depend on real filter combinations (segments, aging receivables).
5. **Report caching**: dashboard and financial aggregates over closed periods are good candidates for short-TTL caching (`Cache::remember`, keyed by organization and filters). This is not implemented because it introduces staleness and needs a product decision.
