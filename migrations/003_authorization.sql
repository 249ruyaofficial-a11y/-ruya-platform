-- =====================================================
-- Phase 3: Authorization System Migration
-- =====================================================

-- 1. جدول الصلاحيات المخصصة لمستخدم بعينه
--    (للتوسع مستقبلاً — الصلاحيات الأساسية محددة في Permissions.php)
CREATE TABLE IF NOT EXISTS user_permissions (
    id         SERIAL NOT NULL,
    user_id    INTEGER NOT NULL,
    permission VARCHAR(100) NOT NULL,
    granted    BOOLEAN   NOT NULL DEFAULT TRUE,
    granted_by INTEGER NULL,
    created_at TIMESTAMP WITH TIME ZONE     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE (user_id, permission),
    CONSTRAINT fk_up_user    FOREIGN KEY (user_id)    REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_up_granted FOREIGN KEY (granted_by) REFERENCES users(user_id) ON DELETE SET NULL
);

-- 2. جدول سجل محاولات الوصول المرفوضة (للـ audit)
CREATE TABLE IF NOT EXISTS access_denied_log (
    id         SERIAL NOT NULL,
    user_id    INTEGER NULL,
    permission VARCHAR(100) NULL,
    url        VARCHAR(500) NULL,
    ip         VARCHAR(45)  NULL,
    created_at TIMESTAMP WITH TIME ZONE     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
);

-- تنظيف تلقائي للسجلات الأقدم من 90 يوماً (يُشغَّل يدوياً أو بـ cron)
-- DELETE FROM access_denied_log WHERE created_at < NOW() - INTERVAL '90 days';

SELECT 'Phase 3 migration done' AS status;
