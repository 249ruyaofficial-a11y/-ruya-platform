-- =====================================================
-- migrations/032_audit_tables.sql
-- v17 Phase 1+4: جداول Audit للـ ProcessRunner و FileUpload
-- =====================================================

-- Process Audit Log (ProcessRunner)
CREATE TABLE IF NOT EXISTS process_audit_log (
    log_id       SERIAL PRIMARY KEY,
    command      VARCHAR(100) NOT NULL,
    context      VARCHAR(200),
    user_id      INT REFERENCES users(user_id) ON DELETE SET NULL,
    exit_code    SMALLINT,
    success      BOOLEAN,
    duration_ms  FLOAT,
    started_at   TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    completed_at TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS idx_process_audit_started
    ON process_audit_log (started_at DESC);

CREATE INDEX IF NOT EXISTS idx_process_audit_user
    ON process_audit_log (user_id) WHERE user_id IS NOT NULL;

-- Upload Audit Log (FileUpload)
CREATE TABLE IF NOT EXISTS upload_audit_log (
    upload_id       SERIAL PRIMARY KEY,
    user_id         INT REFERENCES users(user_id) ON DELETE SET NULL,
    institution_id  INT REFERENCES institutions(institution_id) ON DELETE SET NULL,
    original_name   VARCHAR(200),
    stored_path     VARCHAR(500),
    file_size       INT,
    mime_type       VARCHAR(100),
    uploaded_at     TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_upload_audit_user
    ON upload_audit_log (user_id) WHERE user_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_upload_audit_inst
    ON upload_audit_log (institution_id) WHERE institution_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_upload_audit_date
    ON upload_audit_log (uploaded_at DESC);

SELECT '032 audit tables created' AS status;
