#!/bin/bash
# Laravel scheduler cron for shared hosting (Hostico / cPanel / CloudLinux).
#
# cPanel -> Cron Jobs (every minute, or */5 if the host enforces it):
#   * * * * * /bin/bash /home/USER/path/to/sifu-api/deploy/hostico-cron.sh
#
# Diagnostics (run by hand in cPanel Terminal / SSH):
#   bash deploy/hostico-cron.sh diag
#
# Optional: force a PHP binary with PHP_BIN=/path/to/php in front of the command.
# Log: storage/logs/cron.log (rotated past 5 MB).

set -u

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
LOG_FILE="$APP_DIR/storage/logs/cron.log"
MAX_LOG_BYTES=$((5 * 1024 * 1024))

cd "$APP_DIR" || exit 1
mkdir -p "$APP_DIR/storage/logs"

log() {
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" >> "$LOG_FILE"
}

# PHP >= 8.3, CLI SAPI, with pdo_mysql loaded.
php_ok() {
    "$1" -r 'exit(PHP_SAPI === "cli" && PHP_VERSION_ID >= 80300 && extension_loaded("pdo_mysql") ? 0 : 1);' >/dev/null 2>&1
}

find_php() {
    if [ -n "${PHP_BIN:-}" ]; then
        echo "$PHP_BIN"
        return 0
    fi
    local candidate
    for candidate in \
        /usr/local/bin/php \
        /opt/alt/php84/usr/bin/php \
        /opt/alt/php83/usr/bin/php \
        /opt/cpanel/ea-php84/root/usr/bin/php \
        /opt/cpanel/ea-php83/root/usr/bin/php \
        "$(command -v php 2>/dev/null)"; do
        [ -n "$candidate" ] && [ -x "$candidate" ] && php_ok "$candidate" && { echo "$candidate"; return 0; }
    done
    return 1
}

diag() {
    echo "== App dir: $APP_DIR"
    ls -la artisan .env 2>&1
    echo
    echo "== PHP candidates"
    for p in /usr/local/bin/php /opt/alt/php8*/usr/bin/php /opt/cpanel/ea-php8*/root/usr/bin/php "$(command -v php 2>/dev/null)"; do
        [ -x "$p" ] || continue
        printf '%-45s ' "$p"
        "$p" -r 'echo PHP_VERSION, " ", PHP_SAPI, " pdo_mysql=", extension_loaded("pdo_mysql") ? "yes" : "NO", " mbstring=", extension_loaded("mbstring") ? "yes" : "NO", " pcntl=", extension_loaded("pcntl") ? "yes" : "no", PHP_EOL;' 2>&1
    done
    echo
    PHP="$(find_php)" || { echo "!! No usable PHP (>= 8.3 cli + pdo_mysql) found. Set PHP_BIN=..."; exit 1; }
    echo "== Selected PHP: $PHP"
    echo
    echo "== .env queue settings"
    grep -E '^(APP_ENV|QUEUE_CONNECTION|QUEUE_WORK_VIA_SCHEDULER|CACHE_STORE|DB_QUEUE_RETRY_AFTER)=' .env 2>&1
    [ -f bootstrap/cache/config.php ] && echo "!! Config is cached (bootstrap/cache/config.php): after changing .env run: $PHP artisan config:clear"
    echo
    echo "== Effective config"
    "$PHP" artisan tinker --execute='echo "queue.default=".config("queue.default").PHP_EOL."queue.work_via_scheduler=".var_export(config("queue.work_via_scheduler"), true).PHP_EOL."cache.default=".config("cache.default").PHP_EOL."timezone=".config("app.timezone")." now=".now().PHP_EOL;' 2>&1
    echo
    echo "== schedule:list"
    "$PHP" artisan schedule:list 2>&1
    echo
    echo "== schedule:run (now)"
    "$PHP" artisan schedule:run -v 2>&1
    echo
    echo "== email:queue-status"
    "$PHP" artisan email:queue-status 2>&1
    echo
    echo "== Last cron.log lines"
    tail -n 30 "$LOG_FILE" 2>/dev/null || echo "(no cron.log yet: the cron has never run this script)"
    echo
    echo "== Last laravel.log errors"
    grep -E '\.(ERROR|CRITICAL|ALERT|EMERGENCY):' storage/logs/laravel*.log 2>/dev/null | tail -n 10
}

if [ "${1:-}" = "diag" ]; then
    diag
    exit 0
fi

# Rotate log
if [ -f "$LOG_FILE" ] && [ "$(stat -c %s "$LOG_FILE" 2>/dev/null || echo 0)" -gt "$MAX_LOG_BYTES" ]; then
    mv -f "$LOG_FILE" "$LOG_FILE.1"
fi

PHP="$(find_php)" || { log "ERROR: no usable PHP (>= 8.3 cli + pdo_mysql) found; set PHP_BIN"; exit 1; }

log "start schedule:run (php=$PHP)"
"$PHP" artisan schedule:run --no-interaction >> "$LOG_FILE" 2>&1
status=$?
log "end schedule:run (exit=$status)"
exit $status
