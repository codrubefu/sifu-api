#!/bin/bash
# MySQL backup: mysqldump -> zip -> Google Drive (rclone), with local and remote retention.
#
# Cron (cPanel -> Cron Jobs), e.g. daily at 03:17:
#   17 3 * * * /bin/bash /home/USER/path/to/sifu-api/deploy/db-backup.sh
#
# Manual run / checks:
#   bash deploy/db-backup.sh           # full backup + upload
#   bash deploy/db-backup.sh check     # checks config, mysqldump, zip, rclone and the remote; no backup
#
# Database credentials are read from the app's .env (DB_HOST, DB_PORT, DB_DATABASE,
# DB_USERNAME, DB_PASSWORD, DB_SOCKET). Variables already set in the environment win.
#
# Optional settings (environment variables or deploy/db-backup.conf, KEY=value lines):
#   BACKUP_DIR        local folder for archives   (default: $HOME/backups/sifu-api, outside public_html)
#   KEEP_LOCAL_DAYS   local retention in days      (default: 7)
#   RCLONE_BIN        path to rclone               (default: $HOME/bin/rclone, then PATH)
#   RCLONE_REMOTE     rclone remote name           (default: gdrive)
#   GDRIVE_DIR        folder on Google Drive       (default: sifu-api-backups)
#   KEEP_REMOTE_DAYS  Drive retention in days      (default: 30; 0 = never delete)
#   SKIP_UPLOAD=1     only create the local archive
#
# Log: storage/logs/db-backup.log (rotated past 5 MB). Errors also go to stderr, so cron
# mails them when cPanel "Cron Email" is set.

set -uo pipefail
umask 077

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="$APP_DIR/.env"
CONF_FILE="$APP_DIR/deploy/db-backup.conf"
LOG_FILE="$APP_DIR/storage/logs/db-backup.log"
MAX_LOG_BYTES=$((5 * 1024 * 1024))

mkdir -p "$APP_DIR/storage/logs"

log() {
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" >> "$LOG_FILE"
}

fail() {
    log "ERROR: $*"
    echo "db-backup ERROR: $*" >&2
    exit 1
}

# Reads KEY from a dotenv-style file without executing it.
# Handles "quoted", 'quoted' and unquoted values with an inline " # comment".
read_env() {
    local key="$1" file="$2" line value
    [ -f "$file" ] || return 0
    line="$(grep -E "^[[:space:]]*(export[[:space:]]+)?${key}=" "$file" | tail -n 1)" || return 0
    value="${line#*=}"
    value="${value%$'\r'}"
    if [[ "$value" =~ ^\"(.*)\"[[:space:]]*(#.*)?$ ]]; then
        value="${BASH_REMATCH[1]}"
        value="${value//\\\"/\"}"
        value="${value//\\\\/\\}"
    elif [[ "$value" =~ ^\'(.*)\'[[:space:]]*(#.*)?$ ]]; then
        value="${BASH_REMATCH[1]}"
    else
        value="$(printf '%s' "$value" | sed -E 's/[[:space:]]+#.*$//; s/[[:space:]]+$//')"
    fi
    printf '%s' "$value"
}

# Environment value first, then the given file, then the default.
setting() {
    local key="$1" file="$2" default="${3:-}"
    if [ -n "${!key+x}" ]; then
        printf '%s' "${!key}"
        return
    fi
    local value
    value="$(read_env "$key" "$file")"
    printf '%s' "${value:-$default}"
}

# Escapes a value for a MySQL option file: password="..."
cnf_escape() {
    printf '%s' "$1" | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g'
}

find_bin() {
    local candidate
    for candidate in "$@"; do
        [ -n "$candidate" ] && [ -x "$candidate" ] && { echo "$candidate"; return 0; }
    done
    return 1
}

# ---- Settings -------------------------------------------------------------

DB_CONNECTION="$(setting DB_CONNECTION "$ENV_FILE" mysql)"
DB_HOST="$(setting DB_HOST "$ENV_FILE" 127.0.0.1)"
DB_PORT="$(setting DB_PORT "$ENV_FILE" 3306)"
DB_DATABASE="$(setting DB_DATABASE "$ENV_FILE")"
DB_USERNAME="$(setting DB_USERNAME "$ENV_FILE")"
DB_PASSWORD="$(setting DB_PASSWORD "$ENV_FILE")"
DB_SOCKET="$(setting DB_SOCKET "$ENV_FILE")"

BACKUP_DIR="$(setting BACKUP_DIR "$CONF_FILE" "$HOME/backups/sifu-api")"
KEEP_LOCAL_DAYS="$(setting KEEP_LOCAL_DAYS "$CONF_FILE" 7)"
RCLONE_REMOTE="$(setting RCLONE_REMOTE "$CONF_FILE" gdrive)"
GDRIVE_DIR="$(setting GDRIVE_DIR "$CONF_FILE" sifu-api-backups)"
KEEP_REMOTE_DAYS="$(setting KEEP_REMOTE_DAYS "$CONF_FILE" 30)"
SKIP_UPLOAD="$(setting SKIP_UPLOAD "$CONF_FILE" 0)"
RCLONE_BIN="$(setting RCLONE_BIN "$CONF_FILE")"

[[ "$KEEP_LOCAL_DAYS" =~ ^[0-9]+$ ]] || fail "KEEP_LOCAL_DAYS must be a number"
[[ "$KEEP_REMOTE_DAYS" =~ ^[0-9]+$ ]] || fail "KEEP_REMOTE_DAYS must be a number"

DUMP_BIN="$(find_bin "$(command -v mysqldump 2>/dev/null)" "$(command -v mariadb-dump 2>/dev/null)" /usr/bin/mysqldump /usr/local/bin/mysqldump)" || DUMP_BIN=""
ZIP_BIN="$(command -v zip 2>/dev/null)" || ZIP_BIN=""
RCLONE_BIN="$(find_bin "$RCLONE_BIN" "$HOME/bin/rclone" "$(command -v rclone 2>/dev/null)")" || RCLONE_BIN=""
REMOTE_PATH="${RCLONE_REMOTE}:${GDRIVE_DIR}"

# ---- check mode -----------------------------------------------------------

if [ "${1:-}" = "check" ]; then
    echo "== App dir:     $APP_DIR"
    echo "== Connection:  $DB_CONNECTION  db=${DB_DATABASE:-<empty>}  user=${DB_USERNAME:-<empty>}  host=$DB_HOST:$DB_PORT${DB_SOCKET:+  socket=$DB_SOCKET}"
    echo "== mysqldump:   ${DUMP_BIN:-NOT FOUND}"
    echo "== zip:         ${ZIP_BIN:-not found (gzip fallback)}"
    echo "== rclone:      ${RCLONE_BIN:-NOT FOUND}"
    echo "== Local dir:   $BACKUP_DIR (keep $KEEP_LOCAL_DAYS days)"
    echo "== Drive:       $REMOTE_PATH (keep $KEEP_REMOTE_DAYS days)"
    if [ -n "$RCLONE_BIN" ] && [ "$SKIP_UPLOAD" != "1" ]; then
        echo
        echo "== rclone remote listing ($REMOTE_PATH)"
        "$RCLONE_BIN" mkdir "$REMOTE_PATH" 2>&1 && "$RCLONE_BIN" lsl "$REMOTE_PATH" 2>&1 | tail -n 10
    fi
    echo
    echo "== Last db-backup.log lines"
    tail -n 15 "$LOG_FILE" 2>/dev/null || echo "(no log yet)"
    exit 0
fi

# ---- Preconditions --------------------------------------------------------

[ "$DB_CONNECTION" = "mysql" ] || [ "$DB_CONNECTION" = "mariadb" ] || fail "DB_CONNECTION=$DB_CONNECTION is not mysql/mariadb"
[ -n "$DB_DATABASE" ] || fail "DB_DATABASE is empty (.env not found or not set)"
[ -n "$DB_USERNAME" ] || fail "DB_USERNAME is empty"
[ -n "$DUMP_BIN" ] || fail "mysqldump not found"
if [ "$SKIP_UPLOAD" != "1" ] && [ -z "$RCLONE_BIN" ]; then
    fail "rclone not found (install it in \$HOME/bin or set RCLONE_BIN; see docs/db-backup.md)"
fi

# Rotate log
if [ -f "$LOG_FILE" ] && [ "$(stat -c %s "$LOG_FILE" 2>/dev/null || echo 0)" -gt "$MAX_LOG_BYTES" ]; then
    mv -f "$LOG_FILE" "$LOG_FILE.1"
fi

mkdir -p "$BACKUP_DIR" || fail "cannot create $BACKUP_DIR"
chmod 700 "$BACKUP_DIR" 2>/dev/null

# One run at a time (a slow dump must not overlap the next cron run).
exec 9> "$BACKUP_DIR/.db-backup.lock"
if command -v flock >/dev/null 2>&1; then
    flock -n 9 || fail "another backup is still running"
fi

# ---- Dump -----------------------------------------------------------------

STAMP="$(date '+%Y-%m-%d_%H%M%S')"
BASENAME="${DB_DATABASE}_${STAMP}"
SQL_FILE="$BACKUP_DIR/$BASENAME.sql"
CNF_FILE="$(mktemp "$BACKUP_DIR/.my.cnf.XXXXXX")" || fail "mktemp failed"

cleanup() {
    rm -f "$CNF_FILE" "$SQL_FILE"
}
trap cleanup EXIT

# Credentials go through an option file, never on the command line (visible in `ps`).
{
    echo "[client]"
    echo "user=\"$(cnf_escape "$DB_USERNAME")\""
    echo "password=\"$(cnf_escape "$DB_PASSWORD")\""
    if [ -n "$DB_SOCKET" ]; then
        echo "socket=\"$(cnf_escape "$DB_SOCKET")\""
    else
        echo "host=\"$(cnf_escape "$DB_HOST")\""
        echo "port=$DB_PORT"
    fi
} > "$CNF_FILE"

log "start dump db=$DB_DATABASE"
started=$(date +%s)

# --single-transaction: consistent InnoDB snapshot without locking tables.
# --no-tablespaces: shared hosting users lack the PROCESS privilege.
"$DUMP_BIN" --defaults-extra-file="$CNF_FILE" \
    --single-transaction --quick --routines --triggers --events \
    --no-tablespaces --hex-blob --default-character-set=utf8mb4 \
    "$DB_DATABASE" > "$SQL_FILE" 2>> "$LOG_FILE"
dump_status=$?
if [ $dump_status -ne 0 ]; then
    # --events needs the EVENT privilege: retry without it before giving up.
    log "dump exit=$dump_status, retrying without --events"
    "$DUMP_BIN" --defaults-extra-file="$CNF_FILE" \
        --single-transaction --quick --routines --triggers \
        --no-tablespaces --hex-blob --default-character-set=utf8mb4 \
        "$DB_DATABASE" > "$SQL_FILE" 2>> "$LOG_FILE" || fail "mysqldump failed (see $LOG_FILE)"
fi

tail -n 1 "$SQL_FILE" | grep -q -- "-- Dump completed" || fail "dump is incomplete (no 'Dump completed' trailer)"

# ---- Compress -------------------------------------------------------------

if [ -n "$ZIP_BIN" ]; then
    ARCHIVE="$BACKUP_DIR/$BASENAME.zip"
    "$ZIP_BIN" -q -j -9 "$ARCHIVE" "$SQL_FILE" >> "$LOG_FILE" 2>&1 || fail "zip failed"
    "$ZIP_BIN" -T -q "$ARCHIVE" >> "$LOG_FILE" 2>&1 || fail "zip integrity test failed"
else
    ARCHIVE="$BACKUP_DIR/$BASENAME.sql.gz"
    gzip -9 -c "$SQL_FILE" > "$ARCHIVE" || fail "gzip failed"
    gzip -t "$ARCHIVE" || fail "gzip integrity test failed"
fi
rm -f "$SQL_FILE"
chmod 600 "$ARCHIVE"

size="$(du -h "$ARCHIVE" | cut -f1)"
log "archive $(basename "$ARCHIVE") ($size) in $(( $(date +%s) - started ))s"

# ---- Upload to Google Drive -----------------------------------------------

if [ "$SKIP_UPLOAD" != "1" ]; then
    "$RCLONE_BIN" copy "$ARCHIVE" "$REMOTE_PATH" \
        --retries 3 --low-level-retries 10 --log-level ERROR >> "$LOG_FILE" 2>&1 \
        || fail "upload to $REMOTE_PATH failed (local copy kept: $ARCHIVE)"
    log "uploaded to $REMOTE_PATH"

    if [ "$KEEP_REMOTE_DAYS" -gt 0 ]; then
        "$RCLONE_BIN" delete "$REMOTE_PATH" --min-age "${KEEP_REMOTE_DAYS}d" \
            --include "${DB_DATABASE}_*" --log-level ERROR >> "$LOG_FILE" 2>&1 \
            || log "WARNING: remote retention cleanup failed"
    fi
fi

# ---- Local retention ------------------------------------------------------

find "$BACKUP_DIR" -maxdepth 1 -type f \( -name "${DB_DATABASE}_*.zip" -o -name "${DB_DATABASE}_*.sql.gz" \) \
    -mtime "+$KEEP_LOCAL_DAYS" -delete 2>> "$LOG_FILE"

log "done ($(( $(date +%s) - started ))s)"
exit 0
