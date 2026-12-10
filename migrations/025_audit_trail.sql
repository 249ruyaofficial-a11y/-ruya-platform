-- =====================================================
-- 025_audit_trail.sql — Centralized Audit Trail
-- =====================================================

CREATE TABLE IF NOT EXISTS audit_logs (
    audit_id        BIGSERIAL    PRIMARY KEY,
    user_id         INT          REFERENCES users(user_id) ON DELETE SET NULL,
    action          VARCHAR(80)  NOT NULL,  -- 'user.create' | 'grade.edit' | 'login' ...
    entity_type     VARCHAR(60),            -- 'users' | 'grades' | 'courses' ...
    entity_id       INT,
    old_data        JSONB,
    new_data        JSONB,
    ip_address      INET,
    user_agent      VARCHAR(300),
    institution_id  INT          REFERENCES institutions(institution_id) ON DELETE SET NULL,
    severity        VARCHAR(20)  NOT NULL DEFAULT 'info',  -- info | warning | critical
    created_at      TIMESTAMPTZ  NOT NULL DEFAULT NOW()
);

-- Indexes للاستعلامات الشائعة
CREATE INDEX IF NOT EXISTS idx_audit_user_id
    ON audit_logs (user_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_audit_entity
    ON audit_logs (entity_type, entity_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_audit_action
    ON audit_logs (action, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_audit_institution
    ON audit_logs (institution_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_audit_severity
    ON audit_logs (severity, created_at DESC)
    WHERE severity IN ('warning', 'critical');

-- تنظيف تلقائي: احتفظ بـ 365 يوم فقط
-- يُشغَّل بـ cron: DELETE FROM audit_logs WHERE created_at < NOW() - INTERVAL '365 days';
