-- RUYA-MIGRATION: MANUAL-REVIEW
-- =====================================================
-- Migration 007: Security Logging Tables
-- اقتراح للمراجعة — لا تنفذ قبل الموافقة
-- =====================================================

-- =====================================================
-- 1. تحسين activity_log الحالي بإضافة أعمدة
-- =====================================================
-- التأثير: تعديل جدول موجود — لا يكسر البيانات الحالية
-- الخطر: منخفض — ADD COLUMN فقط

ALTER TABLE activity_log
    ADD COLUMN IF NOT EXISTS session_id  VARCHAR(128)  NULL,
    ADD COLUMN IF NOT EXISTS user_agent  VARCHAR(500)  NULL,
    ADD COLUMN IF NOT EXISTS method      VARCHAR(10)   NULL,
    ADD COLUMN IF NOT EXISTS endpoint    VARCHAR(255)  NULL,
    ADD COLUMN IF NOT EXISTS metadata    JSONB          NULL;

ALTER TABLE activity_log

-- =====================================================
-- 2. security_events — أحداث أمنية هيكلية
-- =====================================================
-- يُستخدم لـ: CSRF_FAIL, LOGIN_FAIL, UPLOAD_BLOCKED, RATE_LIMIT, etc.

CREATE TABLE IF NOT EXISTS security_events (
    event_id    BIGSERIAL PRIMARY KEY,
    event_type  VARCHAR(50)   NOT NULL,       -- LOGIN_FAIL, CSRF_FAIL, UPLOAD_BLOCKED
    severity TEXT CHECK (severity IN ('low','medium','high','critical')) NOT NULL DEFAULT 'medium',
    user_id     INT           NULL,            -- NULL = unauthenticated
    ip_address  VARCHAR(50)   NOT NULL,
    user_agent  VARCHAR(500)  NULL,
    endpoint    VARCHAR(255)  NULL,
    details     JSONB          NULL,            -- بيانات إضافية مرنة
    created_at  TIMESTAMP WITH TIME ZONE     NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_type_time   (event_type, created_at),
    INDEX idx_ip_time     (ip_address, created_at),
    INDEX idx_user_time   (user_id, created_at),
    INDEX idx_severity    (severity, created_at),
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE SET NULL
);

-- =====================================================
-- 3. failed_logins — تتبع محاولات الدخول الفاشلة
-- =====================================================
-- منفصل عن login_attempts (الذي يُستخدم للحجب)
-- هذا للتحليل التاريخي

CREATE TABLE IF NOT EXISTS failed_logins (
    id          BIGSERIAL PRIMARY KEY,
    email_hash  VARCHAR(64)   NOT NULL,    -- hash(email) — ليس النص الكامل
    ip_address  VARCHAR(50)   NOT NULL,
    user_agent  VARCHAR(500)  NULL,
    reason      VARCHAR(100)  NULL,        -- wrong_password, account_locked, not_found
    created_at  TIMESTAMP WITH TIME ZONE     NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_ip_time    (ip_address, created_at),
    INDEX idx_email_time (email_hash, created_at),
    INDEX idx_created    (created_at)
);

-- retention: حذف تلقائي بعد 90 يوم (عبر event scheduler أو cron)
-- DELETE FROM failed_logins WHERE created_at < NOW() - INTERVAL '90 days';

-- =====================================================
-- 4. suspicious_activity — أنماط مشبوهة
-- =====================================================

CREATE TABLE IF NOT EXISTS suspicious_activity (
    id           BIGSERIAL PRIMARY KEY,
    pattern_type VARCHAR(50)   NOT NULL,   -- rapid_requests, enum_attack, multi_ip_login
    ip_address   VARCHAR(50)   NOT NULL,
    user_id      INT           NULL,
    score        SMALLINT       NOT NULL DEFAULT 1,   -- درجة الخطورة 1-10
    details      JSONB          NULL,
    resolved     BOOLEAN    NOT NULL DEFAULT FALSE,
    created_at   TIMESTAMP WITH TIME ZONE     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at  TIMESTAMP WITH TIME ZONE     NULL,

    INDEX idx_ip_pattern  (ip_address, pattern_type),
    INDEX idx_unresolved  (resolved, score DESC),
    INDEX idx_created     (created_at),
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE SET NULL
);

-- =====================================================
-- تقديرات الحجم والأداء
-- =====================================================
-- security_events: ~1000 حدث/يوم = 365K/سنة ≈ 50MB
-- failed_logins:   ~500/يوم = 182K/سنة ≈ 30MB
-- suspicious_activity: نادرة — < 1MB/سنة
-- التأثير على الأداء: منخفض (INSERT async محتمل)

SELECT 'Migration 007 preview complete — awaiting approval' AS status;

CREATE INDEX IF NOT EXISTS idx_action_time ON activity_log (action, created_at);
CREATE INDEX IF NOT EXISTS idx_user_time ON activity_log (user_id, created_at);