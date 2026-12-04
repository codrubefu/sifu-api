# Production deployment security baseline

These controls are mandatory for every production deployment:

* **HTTPS only:** terminate TLS with a currently supported protocol at the ingress, redirect HTTP to HTTPS, set `APP_URL=https://…`, and never expose the PHP container directly. HSTS is emitted for secure requests; enable it only after every subdomain supports HTTPS.
* **Trusted proxies:** set `TRUSTED_PROXIES` to the explicit comma-separated ingress/load-balancer addresses. Never use an unrestricted wildcard. This is required so client IP rate-limit keys and HTTPS detection cannot be forged.
* **Cookies and headers:** set `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`, `SESSION_SAME_SITE=lax` (or `strict` where possible), and an appropriate `SESSION_DOMAIN`. The application emits HSTS, `nosniff`, frame denial, referrer and permissions headers; the edge must add a beneficiary-approved Content Security Policy.
* **CORS:** fixed frontend origins go in `CORS_ALLOWED_ORIGINS` (comma-separated). Tenant frontends run on variable subdomains (`https://<club>.sifu.ro`) and are matched by `CORS_ALLOWED_ORIGIN_PATTERNS` (comma-separated, anchored PCRE; default `#^https://([a-z0-9-]+\.)*sifu\.ro$#`, HTTPS only). Do not override it with an empty value in production, or every tenant subdomain except those listed explicitly is blocked. Run `php artisan config:clear`/`config:cache` after changing either value.
* **Secrets:** inject `APP_KEY`, database credentials, callback keys, mail/SMS credentials and other secrets from the platform secret manager. Do not commit them, bake them into images, print them in logs, or reuse them between environments. Define an owner and rotation/revocation runbook.
* **Branch access:** branches/locations may reach the application and administrative infrastructure only through the corporate VPN, with individual identities, MFA, least-privilege network rules and centrally retained access logs. Do not allow public-IP bypasses.
* **Authentication:** configure bearer lifetime and the distinct login / password-reset / callback / reports / expensive / public-lookup endpoint limits using the documented environment variables (`RATE_LIMIT_*` in `.env.example`). `RATE_LIMIT_LOGIN_PER_ACCOUNT_PER_HOUR` counts failed logins only. Configure operator and administrator password policy values to the beneficiary's approved baseline; non-zero `*_UNCOMPROMISED_THRESHOLD` values enable compromised-password rejection.

* **Dependencies:** CI (`.github/workflows/ci.yml`) runs `composer audit --locked` on every push/PR and weekly; Dependabot (`.github/dependabot.yml`) proposes Composer and GitHub Actions updates. Do not deploy with open advisories without a documented exception.

After changing a password or suspending a user, all bearer sessions are revoked automatically. During a security incident, the response workflow must call `BearerTokenService::revokeAll($user)`, rotate affected secrets and preserve sanitized authentication logs. For suspected cross-tenant access, `php artisan security:cross-tenant-writes` lists audited writes whose actor belongs to another organization than the record (SEC-001 incident review).

## Database backups

Schedule `deploy/db-backup.sh` (mysqldump → zip in `storage/backups`, 30-day retention plus monthly snapshots from the 1st). Setup, cron line and restore: [db-backup.md](db-backup.md).

## Queue and scheduler

Account mail (forgot password, account created), campaigns, exports and notifications are queued (`QUEUE_CONNECTION=database`) and are only sent while a worker processes the `jobs` table. Every deployment needs the scheduler cron:

```
* * * * * cd /path/to/sifu-api && php artisan schedule:run >> /dev/null 2>&1
```

* **Supervised worker available (VPS/Docker):** run `php artisan queue:work` permanently (supervisor/systemd) and keep `QUEUE_WORK_VIA_SCHEDULER=false`.
* **Shared hosting (no long-running processes, e.g. Hostico):** set `QUEUE_WORK_VIA_SCHEDULER=true`. On each scheduler run (cron every 1–5 minutes) it starts `queue:work database --stop-when-empty --max-time=120 --timeout=90 --tries=3`, which drains the queue and exits (`withoutOverlapping`, no overlap). `DB_QUEUE_RETRY_AFTER` (default 180) must exceed `--timeout`.
* **Global e-mail limit:** `MAIL_MAX_PER_HOUR` (default 500) caps all outgoing mail (every mailer, queued and sync) per clock hour, atomically in the database; over-limit jobs wait in `jobs` for the next window. Full Hostico setup, PHP CLI path, monitoring (`php artisan email:queue-status`) and debugging: [email-queue-hostico.md](email-queue-hostico.md).
