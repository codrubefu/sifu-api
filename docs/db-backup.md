# Database backup

`deploy/db-backup.sh` runs `mysqldump` on the database configured in `.env`, zips the
dump (falls back to `.sql.gz` without `zip`), tests the archive and stores it in
`storage/backups/` (outside `public/`, not web-accessible, ignored by git). Nothing has to
be installed on the server: it needs only `mysqldump`, `zip` and standard shell tools.

Download the archives from there (cPanel File Manager, SFTP).

## Retention

On every run, archives older than 30 days (`KEEP_DAYS`) are deleted, **except** those
created on the 1st of a month (`<db>_YYYY-MM-01_HHMMSS.zip`), which are kept as monthly
snapshots. If the cron did not run on the 1st, that month has no monthly snapshot.
Monthly snapshots accumulate: download and delete them from the server periodically.

## Test and schedule

```bash
bash deploy/db-backup.sh check   # config, tools, existing archives
bash deploy/db-backup.sh         # one real backup
tail storage/logs/db-backup.log
```

cPanel → Cron Jobs (daily at 03:17):

```
17 3 * * * /bin/bash /home/USER/path/to/sifu-api/deploy/db-backup.sh
```

## Settings (optional environment variables)

| Key | Default | Meaning |
|---|---|---|
| `BACKUP_DIR` | `storage/backups` | archive folder (never inside `public/`) |
| `KEEP_DAYS` | `30` | retention; archives from the 1st of a month are always kept |

## Security notes

* Database credentials go to `mysqldump` through a temporary `chmod 600` option file,
  never on the command line; the file is deleted on exit.
* The archives contain personal data: they are `chmod 600`, the folder `chmod 700`.
  Keep downloaded copies in a restricted location.
* A failed or incomplete dump (no `-- Dump completed` trailer) exits non-zero and writes
  to stderr, so cron e-mails it when cPanel "Cron Email" is set.

## Restore

```bash
unzip -p sifu_prod_2026-12-01_031700.zip | mysql -u USER -p DATABASE
```
