# Audit Summary — Sifu ERP (security & performance)

Date: 2026-11-30 · Scope: `sifu-api` (Laravel 13.7, PHP 8.3) + `sifu-ui` (React 19, Vite 8)
· Read-only audit. Full report: [security-performance-audit.md](security-performance-audit.md).

## Overall risk

| Area | Rating | Reason |
|---|---|---|
| Security | **High risk — not ready for multi-tenant production** | One critical, confirmed tenant-isolation failure (SEC-001); outdated framework with relevant advisories (SEC-002). |
| Performance | **Moderate** | Lists are well optimized; specific hotspots in bulk operations, PDF exports and the frontend bundle. |

## Key numbers

- Confirmed security vulnerabilities: **13** — Critical 1 · High 1 · Medium 4 · Low 7.
- Potential risks / design items: **7** (SEC-007, SEC-015–SEC-020).
- Performance issues: **12** — High 1 · Medium 5 · Low 6.
- Test suite (run in an isolated copy): 413 passed, 6 failed (date-dependent tests), 2 skipped.
- Dependency audits: Composer 56 advisories; npm 14 (4 high).

## Top risks

1. **SEC-001 (Critical):** an authenticated user of one organization can read, edit and
   delete other organizations' groups, locations, services, articles, custom fields,
   training groups, event categories, grades and occurrences by changing the ID in the URL.
   Cause: route-model binding runs before bearer authentication, so the tenant scope is off.
2. **SEC-002 (High):** Laravel 13.7.0 and Symfony/Guzzle components with published
   advisories (mail header injection, signed-URL confusion, ReDoS).
3. **SEC-003 (Medium):** anyone can lock an account out of login and password reset for an hour.
4. **SEC-004/005/006 (Medium):** unscoped member search, GDPR erasure of administrators by
   lower-privileged staff, own e-mail change without password.
5. **PERF-001 (High):** bulk registration issues ~17 queries per selected member.

## Top 5 actions

1. Authenticate before route binding; add a route-wide cross-tenant regression test (P0).
2. Upgrade Laravel/Symfony/Guzzle and frontend tooling; gate CI on `composer audit`/`npm audit` (P1).
3. Separate, failure-only rate limits for login and password reset (P1).
4. Fix GDPR erasure guard, user-code search scope, and e-mail re-authentication (P1).
5. Batch eligibility checks in bulk registration; code-split the SPA (P1/P2).

## Limitations

Production configuration, hosting headers/CSP and real data volumes were not
available; no `EXPLAIN ANALYZE`, load test, DAST or git-history secret scan was run.
See section 6 of the full report.
