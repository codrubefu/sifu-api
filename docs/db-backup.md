# Database backup to Google Drive

`deploy/db-backup.sh` runs `mysqldump` on the database configured in `.env`, zips the
dump (falls back to `.sql.gz` without `zip`), checks the archive and uploads it to Google
Drive with [rclone](https://rclone.org). It keeps 7 days of archives locally and
30 days on Drive by default.

## 1. Install rclone on the server (no root needed)

```bash
mkdir -p ~/bin && cd ~/bin
curl -LO https://downloads.rclone.org/rclone-current-linux-amd64.zip
unzip -j rclone-current-linux-amd64.zip '*/rclone' && rm rclone-current-linux-amd64.zip
chmod +x rclone && ~/bin/rclone version
```

## 2. Connect Google Drive

The server has no browser, so the Google login is done on your own computer:

1. On your computer (with rclone installed): `rclone authorize "drive"` – log in to the
   Google account that owns the backups and copy the JSON token it prints.
2. On the server: `~/bin/rclone config` → `n` (new remote) → name `gdrive` → storage `drive`
   → leave client_id/secret empty → scope `1` (full) or `3` (drive.file, sees only files
   rclone created) → `Use web browser to automatically authenticate?` → **n** → paste the token.
3. Test: `~/bin/rclone lsd gdrive:`

Use an OAuth token (as above), not a service account: service accounts have no storage
quota on a personal Google Drive and uploads fail.

The configuration (with the token) is stored in `~/.config/rclone/rclone.conf`. Keep it
`chmod 600`.

## 3. Test and schedule

```bash
bash deploy/db-backup.sh check   # config, binaries, Drive folder
bash deploy/db-backup.sh         # one real backup
tail storage/logs/db-backup.log
```

cPanel → Cron Jobs (daily at 03:17):

```
17 3 * * * /bin/bash /home/USER/path/to/sifu-api/deploy/db-backup.sh
```

## Settings

Environment variables or `deploy/db-backup.conf` (`KEY=value` lines, ignored by git):

| Key | Default | Meaning |
|---|---|---|
| `BACKUP_DIR` | `$HOME/backups/sifu-api` | local archive folder (keep it outside `public_html`) |
| `KEEP_LOCAL_DAYS` | `7` | local retention |
| `RCLONE_BIN` | `~/bin/rclone`, then `PATH` | rclone binary |
| `RCLONE_REMOTE` | `gdrive` | rclone remote name |
| `GDRIVE_DIR` | `sifu-api-backups` | Drive folder |
| `KEEP_REMOTE_DAYS` | `30` | Drive retention (`0` = never delete) |
| `SKIP_UPLOAD` | `0` | `1` = local archive only |

## Security notes

* Database credentials go to `mysqldump` through a temporary `chmod 600` option file,
  never on the command line; the file is deleted on exit.
* The archives contain personal data. Restrict access to the Drive folder. For encryption
  at rest, point `RCLONE_REMOTE` to an rclone `crypt` remote that wraps `gdrive:`
  (`rclone config` → new remote, type `crypt`) and store its passwords separately.
* A failed dump, an incomplete dump (no `-- Dump completed` trailer) or a failed upload
  exits non-zero and writes to stderr, so cron e-mails it when cPanel "Cron Email" is set.

## Restore

```bash
unzip -p sifu_prod_2026-12-03_031700.zip | mysql -u USER -p DATABASE
```
