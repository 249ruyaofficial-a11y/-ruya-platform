#!/bin/bash
APP_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PHP_BIN="${PHP_BIN:-php}"
LOG_FILE="${APP_DIR}/storage/logs/worker.log"
LOCK_FILE="/tmp/ruya_worker.lock"
if [ -f "$LOCK_FILE" ]; then
    LOCK_PID=$(cat "$LOCK_FILE")
    if kill -0 "$LOCK_PID" 2>/dev/null; then exit 0; fi
fi
echo $$ > "$LOCK_FILE"
trap "rm -f $LOCK_FILE" EXIT
$PHP_BIN "$APP_DIR/artisan" queue:work --limit=20 >> "$LOG_FILE" 2>&1
if [ -f "$LOG_FILE" ] && [ $(wc -c < "$LOG_FILE") -gt 10485760 ]; then
    mv "$LOG_FILE" "${LOG_FILE}.1"
fi
