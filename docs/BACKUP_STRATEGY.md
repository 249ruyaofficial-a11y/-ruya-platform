# Ruya Project — PostgreSQL Backup & Recovery Strategy

## 1. Backup Types

| النوع | الأداة | التكرار | الاحتفاظ | الهدف |
|-------|--------|---------|----------|-------|
| Full logical | `pg_dump` | يومي | 30 يوم | سهولة الاستعادة |
| Incremental WAL | `pg_basebackup` + WAL archiving | مستمر | 7 أيام | PITR |
| Schema only | `pg_dump --schema-only` | أسبوعي | 90 يوم | مرجع DDL |
| Pre-migration | `pg_dump` | قبل كل migration | دائم | rollback فوري |

---

## 2. Daily Backup Script

```bash
#!/bin/bash
# /usr/local/bin/ruya_backup.sh
# chmod +x /usr/local/bin/ruya_backup.sh

set -euo pipefail

DB_NAME="ruya"
DB_USER="ruya_migrate"
BACKUP_DIR="/var/backups/ruya"
DATE=$(date +%Y%m%d_%H%M%S)
KEEP_DAYS=30
LOG="/var/log/ruya_backup.log"

mkdir -p "$BACKUP_DIR/daily" "$BACKUP_DIR/schema"

log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" | tee -a "$LOG"; }

# ── Full logical backup ────────────────────────────────────
log "Starting full backup..."
BACKUP_FILE="$BACKUP_DIR/daily/ruya_${DATE}.dump"

PGPASSWORD="$DB_PASS" pg_dump \
    -h localhost \
    -U "$DB_USER" \
    -d "$DB_NAME" \
    --format=custom \
    --compress=9 \
    --no-password \
    --file="$BACKUP_FILE"

SIZE=$(du -sh "$BACKUP_FILE" | cut -f1)
log "Backup complete: $BACKUP_FILE ($SIZE)"

# ── Schema-only backup ────────────────────────────────────
SCHEMA_FILE="$BACKUP_DIR/schema/ruya_schema_${DATE}.sql"
PGPASSWORD="$DB_PASS" pg_dump \
    -h localhost \
    -U "$DB_USER" \
    -d "$DB_NAME" \
    --schema-only \
    --file="$SCHEMA_FILE"
gzip "$SCHEMA_FILE"
log "Schema backup: ${SCHEMA_FILE}.gz"

# ── Integrity verification ────────────────────────────────
log "Verifying backup integrity..."
PGPASSWORD="$DB_PASS" pg_restore \
    --list "$BACKUP_FILE" > /dev/null 2>&1 \
    && log "✅ Backup integrity OK" \
    || { log "❌ Backup integrity FAILED"; exit 1; }

# ── Cleanup old backups ───────────────────────────────────
find "$BACKUP_DIR/daily"  -name "*.dump" -mtime +${KEEP_DAYS} -delete
find "$BACKUP_DIR/schema" -name "*.gz"   -mtime +90            -delete
log "Cleanup complete. Kept last ${KEEP_DAYS} days."

# ── Alert on failure (add your notification here) ─────────
# curl -X POST "$SLACK_WEBHOOK" -d '{"text":"Ruya backup completed: '"$DATE"'"}'
```

---

## 3. Pre-Migration Backup Script

```bash
#!/bin/bash
# يُنفَّذ تلقائياً قبل كل migration
# /usr/local/bin/ruya_premigration_backup.sh

MIGRATION_NAME="${1:-unknown}"
BACKUP_DIR="/var/backups/ruya/pre_migration"
DATE=$(date +%Y%m%d_%H%M%S)

mkdir -p "$BACKUP_DIR"

PGPASSWORD="$DB_PASS" pg_dump \
    -h localhost -U ruya_migrate -d ruya \
    --format=custom --compress=9 \
    --file="$BACKUP_DIR/pre_${MIGRATION_NAME}_${DATE}.dump"

echo "Pre-migration backup: pre_${MIGRATION_NAME}_${DATE}.dump"
```

---

## 4. WAL Archiving (PITR Setup)

```bash
# في postgresql.conf:
wal_level            = replica
archive_mode         = on
archive_command      = 'cp %p /var/backups/ruya/wal/%f'
archive_timeout      = 300   # force WAL switch every 5 minutes
restore_command      = 'cp /var/backups/ruya/wal/%f %p'

# Base backup (weekly):
PGPASSWORD="$DB_PASS" pg_basebackup \
    -h localhost -U ruya_migrate \
    -D /var/backups/ruya/base \
    --format=tar --compress=9 --wal-method=stream \
    --progress --verbose
```

---

## 5. Restore Procedures

### 5a. Full Restore (from pg_dump)

```bash
# 1. إيقاف التطبيق
systemctl stop nginx php-fpm

# 2. حذف DB القديمة وإنشاء جديدة
psql -U postgres -c "DROP DATABASE IF EXISTS ruya;"
psql -U postgres -c "CREATE DATABASE ruya ENCODING 'UTF8' LC_COLLATE 'C' LC_CTYPE 'C' TEMPLATE template0;"

# 3. استعادة
PGPASSWORD="$DB_PASS" pg_restore \
    -h localhost -U ruya_migrate \
    -d ruya --verbose \
    /var/backups/ruya/daily/ruya_YYYYMMDD_HHMMSS.dump

# 4. تحقق
psql -U ruya_app -d ruya -c "SELECT COUNT(*) FROM users;"
psql -U ruya_app -d ruya -c "SELECT COUNT(*) FROM courses;"

# 5. تشغيل التطبيق
systemctl start php-fpm nginx
```

### 5b. PITR — Point-in-Time Recovery

```bash
# استعادة إلى نقطة زمنية محددة (مثلاً: قبل حذف خاطئ)
# 1. وقف PostgreSQL
systemctl stop postgresql

# 2. استعادة base backup
rm -rf /var/lib/postgresql/data/*
tar -xf /var/backups/ruya/base/base.tar.gz -C /var/lib/postgresql/data/

# 3. إنشاء recovery.conf
cat > /var/lib/postgresql/data/recovery.signal << CONF
restore_command = 'cp /var/backups/ruya/wal/%f %p'
recovery_target_time = '2025-06-01 14:30:00'
recovery_target_action = 'promote'
CONF

# 4. تشغيل PostgreSQL — سيطبق WAL حتى الوقت المحدد
systemctl start postgresql
```

---

## 6. Restore Validation Checklist

بعد كل عملية استعادة، تحقق من:

```sql
-- 1. عدد السجلات الأساسية
SELECT 'users'        AS tbl, COUNT(*) FROM users
UNION ALL SELECT 'courses',      COUNT(*) FROM courses
UNION ALL SELECT 'enrollments',  COUNT(*) FROM enrollments
UNION ALL SELECT 'grades',       COUNT(*) FROM grades
UNION ALL SELECT 'attendance',   COUNT(*) FROM attendance;

-- 2. سلامة الـ sequences
SELECT sequence_name, last_value
FROM information_schema.sequences
WHERE sequence_schema = 'public'
ORDER BY sequence_name;

-- 3. سلامة الـ FK constraints
SELECT conname, conrelid::regclass, confrelid::regclass
FROM pg_constraint
WHERE contype = 'f'
ORDER BY conrelid::regclass::text;

-- 4. Indexes سليمة
SELECT schemaname, tablename, indexname
FROM pg_indexes
WHERE schemaname = 'public'
ORDER BY tablename;

-- 5. Extensions موجودة
SELECT extname, extversion FROM pg_extension;

-- 6. Triggers فعّالة
SELECT event_object_table, trigger_name, event_manipulation
FROM information_schema.triggers
WHERE trigger_schema = 'public'
ORDER BY event_object_table;

-- 7. Materialized views محدّثة
SELECT matviewname, ispopulated
FROM pg_matviews
WHERE schemaname = 'public';
```

---

## 7. Cron Schedule

```bash
# crontab -e (as postgres user)

# Daily backup at 2:00 AM
0 2 * * * /usr/local/bin/ruya_backup.sh >> /var/log/ruya_backup.log 2>&1

# Weekly base backup (Sunday 3:00 AM)
0 3 * * 0 pg_basebackup -h localhost -U ruya_migrate -D /var/backups/ruya/base_$(date +\%Y\%m\%d) --format=tar --compress=9 --wal-method=stream

# Refresh materialized views every 15 minutes
*/15 * * * * psql -U ruya_app -d ruya -c "SELECT fn_refresh_all_views();" > /dev/null 2>&1

# Monthly: test restore to staging DB
0 4 1 * * /usr/local/bin/ruya_test_restore.sh >> /var/log/ruya_restore_test.log 2>&1
```

---

## 8. Disaster Recovery Checklist

| الخطوة | الإجراء | الوقت المتوقع |
|--------|---------|--------------|
| 1 | إيقاف التطبيق | 1 دقيقة |
| 2 | تحديد آخر backup سليم | 5 دقائق |
| 3 | إنشاء DB جديدة | 2 دقيقة |
| 4 | تشغيل pg_restore | 5-30 دقيقة حسب الحجم |
| 5 | تشغيل Restore Validation Checklist | 5 دقائق |
| 6 | Refresh materialized views | 2 دقيقة |
| 7 | اختبار login + API | 5 دقائق |
| 8 | تشغيل التطبيق | 1 دقيقة |
| **المجموع** | | **~21-51 دقيقة** |

---

## 9. RPO / RTO Targets

| المقياس | الهدف | الأداة |
|---------|-------|--------|
| RPO (فقدان البيانات الأقصى) | 5 دقائق | WAL archiving |
| RTO (وقت الاستعادة الأقصى) | 1 ساعة | pg_restore |
| Backup retention | 30 يوم | cron cleanup |
| Integrity verification | كل backup | pg_restore --list |

---

## 10. Rollback Plan (Post-Migration)

```bash
# إذا فشل migration وأردت الرجوع:

# 1. استعادة pre-migration backup
psql -U postgres -c "DROP DATABASE ruya;"
psql -U postgres -c "CREATE DATABASE ruya ENCODING 'UTF8' LC_COLLATE 'C' TEMPLATE template0;"
pg_restore -U ruya_migrate -d ruya \
    /var/backups/ruya/pre_migration/pre_<MIGRATION_NAME>_<DATE>.dump

# 2. تحقق من الاستعادة
psql -U ruya_app -d ruya -c "\dt"

# 3. الرجوع للـ MySQL مؤقتاً إذا لزم
# الملفات الأصلية محفوظة في *.mysql.bak.php و *.mysql.bak.sql
```
