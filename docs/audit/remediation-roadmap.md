# Remediation Roadmap — Sifu (sifu-api + sifu-ui)

Audit date: 2026-11-30. Finding details: [security-findings.md](security-findings.md),
[performance-findings.md](performance-findings.md). Effort: XS < 2 h · S ≤ 1 day ·
M 2–4 days · L 1–2 weeks (one developer familiar with the code base).

Each item lists its prerequisites. Items without prerequisites can start in parallel.

**Status 2026-11-30 (branch `claude/charming-galileo-wd0hqt`):** P0.1–P0.3, P1.1 (API part),
P1.2 (API part), P1.3–P1.7 and P3.11 (the 6 date-dependent tests) are implemented and tested;
the full API suite passes (440 tests). Open: P0.4 needs the
`php artisan security:cross-tenant-writes` command run on production data (and a web-log
review for reads); the `sifu-ui` half of P1.1/P1.2 (`npm update`, `npm audit` in CI) belongs
to the UI repository. Details per item are in the "Status" column below.

---

## P0 — Immediate (block new releases until done)

| # | Item | Findings | Effort | Depends on | Status |
|---|---|---|---|---|---|
| P0.1 | Fix test isolation: helper that calls `Auth::forgetGuards()` before every request in Feature tests; add a failing test reproducing cross-tenant `GET/PATCH/DELETE` on groups, locations, services, articles, custom fields, training groups, event categories, occurrences, grades. | SEC-001 | S | — | Done — `Tests\TestCase::call()` forgets guards; `CrossTenantRouteBindingTest`. |
| P0.2 | Authenticate before route-model binding: `AuthenticateBearerToken implements AuthenticatesRequests` (or `prependToPriorityList`). Re-run the full suite. | SEC-001 | XS–S | P0.1 | Done — `AuthenticateBearerToken implements AuthenticatesRequests`. |
| P0.3 | Defence in depth: shared ownership check (policy/trait) on all tenant-bound controllers; data-driven route test asserting 404 for foreign IDs on every `{model}` route. | SEC-001 | M | P0.2 | Done — `EnsureRouteModelsBelongToOrganization` + data-driven route test. |
| P0.4 | Incident review: query `audit_logs` (and web logs if retained) for writes where the actor's organization differs from the record's organization; inform affected tenants if any are found. | SEC-001 | S | — | Tooling done (`security:cross-tenant-writes`); run on production pending. |

Why first: SEC-001 lets any authenticated tenant user read, modify and delete
other tenants' data today. P0.2 alone is a small change; P0.1 is what makes it
verifiable and prevents regression.

---

## P1 — High priority (next 1–2 weeks)

| # | Item | Findings | Effort | Depends on | Status |
|---|---|---|---|---|---|
| P1.1 | Upgrade `laravel/framework` (≥ 13.40), `symfony/*` (latest 7.4.x), `guzzlehttp/*`, `league/commonmark`; then `npm update` for `vite`, `react-router-dom`, `i18next`, `typescript-eslint`. Full API test run + UI build. | SEC-002, SEC-018 | S–M | P0.2 (to test on a correct baseline) | API done (laravel/framework 13.44.1, `composer audit` clean); UI pending (other repo). |
| P1.2 | Add `composer audit` and `npm audit --audit-level=high` to CI; enable Dependabot/Renovate. | SEC-002 | XS | — | API done (`.github/workflows/ci.yml`, `dependabot.yml`); UI pending. |
| P1.3 | Split login and password-reset limiters; count only failed logins for the per-account cap; normalize `organization_id` in keys. | SEC-003, SEC-008, PERF-009 | S | — | Done — `LoginAttemptLimiter`, `password-reset`/`reports`/`public-lookup` limiters. |
| P1.4 | Apply `PrivilegeGuard::targetExceedsActor` to GDPR erasure request/process and administrative consent. | SEC-005 | XS | — | Done. |
| P1.5 | Apply location + instructor scopes to `/users/search/user-code`; minimum search length; slim resource. | SEC-004 | XS | — | Done — `UserCodeSearchResource`, min. 3 characters. |
| P1.6 | Require `current_password` on every self e-mail change (`UpdateUserRequest`, `GdprController::rectify`); optional confirm-new-address flow. | SEC-006 | S | — | Done (also covers own password change via `PATCH /users/{self}`). |
| P1.7 | Batch eligibility in `bulkStore`; cap `user_ids`; query-count regression test. | PERF-001 | M | PERF-002 design decision (can share the derived-status helper) | Done — `evaluateUsersForEvent`, `user_ids` ≤ 200, query-count test. |

---

## P2 — Important improvements (within 1–2 months)

| # | Item | Findings | Effort | Depends on |
|---|---|---|---|---|
| P2.1 | Session hardening: token lifetime 8–12 h + idle expiry; stop persisting the user object in `localStorage`; strict CSP at the SPA host (Report-Only first). | SEC-007 | M | Hosting access for CSP |
| P2.2 | Retention jobs: prune expired tokens, used reset tokens, expired GDPR/report export files; agree log retention with the beneficiary. | SEC-010, PERF-010 | S | Retention policy (client decision) |
| P2.3 | Remove `push_token` from `UserResource`; refuse cross-user device re-assignment. | SEC-011 | XS | UI check that nothing reads `push_token` |
| P2.4 | Password policy: implement `uncompromised` as documented, admin min 12, reset link 60 min, policy computed from requested groups. | SEC-013 | S | Beneficiary approval of the policy |
| P2.5 | SMTP guard: reject unresolvable hosts, block CGNAT/NAT64/6to4/benchmark ranges, pin resolved IP. | SEC-009 | S | — |
| P2.6 | Read paths without writes: derive effective service status in SQL; keep transitions in jobs/commands. | PERF-002 | M | — |
| P2.7 | Queue the financial ZIP; store issued PDFs/XML once. | PERF-003 | M | — |
| P2.8 | UI code splitting: lazy ERP sections, separate `recharts` chunk, on-demand locales; bundle-size budget in CI. | PERF-005 | M | — |
| P2.9 | Add a UI test runner (Vitest + Testing Library), then add `AbortSignal` support to both transports and abort stale requests; debounce filters. | PERF-006 | M | Test runner first |
| P2.10 | Member search strategy (prefix/FULLTEXT/generated column) validated with `EXPLAIN ANALYZE` on production-sized data. | PERF-004 | S–M | Production-sized dataset |

---

## P3 — Optimization and long-term

| # | Item | Findings | Effort |
|---|---|---|---|
| P3.1 | Slim list resources for users and other large lists. | PERF-007 | S |
| P3.2 | Per-request memoization of effective rights. | PERF-008 | S |
| P3.3 | Safe `.env.example` defaults; container refuses to start in production without `.env`; drop CORS headers from Nginx. | SEC-015, SEC-016 | XS |
| P3.4 | Payment callback timestamp/nonce and per-organization secrets (coordinate with provider). | SEC-017 | S |
| P3.5 | Validate entity type/ownership for custom-field values. | SEC-014 | XS |
| P3.6 | Upload hardening: guessed extension, fail-closed antivirus in production. | SEC-012 | XS |
| P3.7 | Decide the peer-administrator model (owner role, re-auth for privileged edits). | SEC-019 | S |
| P3.8 | CORS `supports_credentials=false`, fix default origins. | SEC-020 | XS |
| P3.9 | Redis for cache/limiter where hosting allows; cursor pagination for log feeds. | PERF-011, PERF-012 | S–M |
| P3.10 | Static analysis (Larastan level 5+, `eslint-plugin-security`), secret scanning (`gitleaks`) in CI. | Architecture | S |
| P3.11 | Make date-dependent tests deterministic (`Carbon::setTestNow`) — 6 tests currently fail because hard-coded September 2026 dates are now in the past. | Architecture | XS |

---

## Dependency graph (summary)

```
P0.1 ──► P0.2 ──► P0.3
            │
            └──► P1.1 (upgrade on a correct baseline) ──► P1.2
P1.7 ◄── shares derived-status helper ──► P2.6
P2.9 (test runner) ──► abort/debounce refactor
P2.1 needs hosting access; P2.2 / P2.4 need beneficiary decisions
```

## Indicative total effort

| Priority | Effort |
|---|---|
| P0 | 3–5 days |
| P1 | 6–9 days |
| P2 | 3–4 weeks |
| P3 | 1.5–2 weeks |
