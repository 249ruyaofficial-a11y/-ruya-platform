#!/bin/bash
# =====================================================
# scripts/backup.sh — Automated Database + Files Backup
# Cron: 0 3 * * * /var/www/ruya/scripts/backup.sh
# Env: BACKUP_DIR, DB_NAME, DB_USER, DB_PASS, DB_HOST
# Optional: S3_BUCKET for remote upload
# =====================================================
set -euo pipefail

ROOT="$(dirname "$(dirname "$0")")"
BACKUP_DIR="${BACKUP_DIR:-${ROOT}/storage/backups}"
DATE=$(date +%Y%m%d_%H%M%S)
DB_NAME="${DB_NAME:-ruya}"
DB_USER="${DB_USER:-ruya_app}"
DB_HOST="${DB_HOST:-127.0.0.1}"
KEEP_DAYS="${BACKUP_KEEP_DAYS:-14}"
LOG="${ROOT}/logs/backup.log"

mkdir -p "$BACKUP_DIR"

log() { echo "[$(date +'%Y-%m-%d %H:%M:%S')] $*" | tee -a "$LOG"; }

log "=== Backup started: ${DATE} ==="

# ── Database backup ──────────────────────────────────
DB_FILE="${BACKUP_DIR}/db_${DATE}.sql.gz"
log "Dumping database: ${DB_NAME}"
PGPASSWORD="${DB_PASS:-}" pg_dump \
    -h "${DB_HOST}" -U "${DB_USER}" \
    --no-password \
    --format=plain \
    --no-owner \
    --no-acl \
    "${DB_NAME}" | gzip -9 > "${DB_FILE}"

DB_SIZE=$(du -sh "$DB_FILE" | cut -f1)
log "Database backup: ${DB_FILE} (${DB_SIZE})"

# ── Uploads backup ────────────────────────────────────
UPLOADS_DIR="${ROOT}/storage/uploads"
if [ -d "$UPLOADS_DIR" ]; then
    UPLOADS_FILE="${BACKUP_DIR}/uploads_${DATE}.tar.gz"
    tar -czf "${UPLOADS_FILE}" -C "${ROOT}/storage" uploads/
    UPLOADS_SIZE=$(du -sh "$UPLOADS_FILE" | cut -f1)
    log "Uploads backup: ${UPLOADS_FILE} (${UPLOADS_SIZE})"
fi

# ── Upload to S3 (optional) ──────────────────────────
if [ -n "${S3_BUCKET:-}" ] && command -v aws &>/dev/null; then
    log "Uploading to S3: ${S3_BUCKET}"
    aws s3 cp "${DB_FILE}" "s3://${S3_BUCKET}/backups/db/"
    [ -f "${UPLOADS_FILE:-}" ] && aws s3 cp "${UPLOADS_FILE}" "s3://${S3_BUCKET}/backups/uploads/"
    log "S3 upload complete"
fi

# ── Cleanup old backups ───────────────────────────────
log "Cleaning backups older than ${KEEP_DAYS} days"
find "${BACKUP_DIR}" -name "*.sql.gz"    -mtime "+${KEEP_DAYS}" -delete
find "${BACKUP_DIR}" -name "*.tar.gz"   -mtime "+${KEEP_DAYS}" -delete

# ── Verify backup integrity ──────────────────────────
if gzip -t "${DB_FILE}" 2>/dev/null; then
    log "✅ Database backup integrity: OK"
else
    log "❌ Database backup CORRUPTED: ${DB_FILE}"
    exit 1
fi

log "=== Backup completed successfully ==="

# Record in DB (optional — don't fail if DB is down)
PGPASSWORD="${DB_PASS:-}" psql \
    -h "${DB_HOST}" -U "${DB_USER}" "${DB_NAME}" \
    -c "INSERT INTO system_health (service, status, checked_at) VALUES ('backup', 'ok', NOW())" \
    >> /dev/null 2>&1 || true
