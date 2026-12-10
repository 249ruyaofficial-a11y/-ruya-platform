-- =====================================================
-- 027_backup_system.sql — Backup System Tables
-- =====================================================

CREATE TABLE IF NOT EXISTS backup_logs (
    backup_id       BIGSERIAL    PRIMARY KEY,
    backup_type     VARCHAR(20)  NOT NULL,     -- 'database' | 'uploads' | 'full'
    filename        VARCHAR(300) NOT NULL,
    file_size_bytes BIGINT,
    checksum        VARCHAR(64),               -- SHA256
    storage         VARCHAR(20)  NOT NULL DEFAULT 'local',  -- 'local' | 's3' | 'r2'
    storage_path    VARCHAR(500),
    status          VARCHAR(20)  NOT NULL DEFAULT 'pending', -- pending|success|failed|verified
    error_msg       TEXT,
    started_at      TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    completed_at    TIMESTAMPTZ,
    verified_at     TIMESTAMPTZ,
    expires_at      TIMESTAMPTZ,               -- NULL = احتفظ إلى الأبد
    created_by      VARCHAR(30)  DEFAULT 'cron'  -- 'cron' | 'admin' | 'system'
);

CREATE TABLE IF NOT EXISTS restore_logs (
    restore_id      BIGSERIAL    PRIMARY KEY,
    backup_id       BIGINT       REFERENCES backup_logs(backup_id) ON DELETE SET NULL,
    restored_by     INT          REFERENCES users(user_id) ON DELETE SET NULL,
    restore_type    VARCHAR(20)  NOT NULL,
    status          VARCHAR(20)  NOT NULL DEFAULT 'pending',
    error_msg       TEXT,
    started_at      TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    completed_at    TIMESTAMPTZ,
    notes           TEXT
);

CREATE INDEX IF NOT EXISTS idx_backup_logs_type_status
    ON backup_logs (backup_type, status, started_at DESC);
CREATE INDEX IF NOT EXISTS idx_backup_logs_status
    ON backup_logs (status, started_at DESC);
