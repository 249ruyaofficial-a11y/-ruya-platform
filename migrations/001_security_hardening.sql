-- =====================================================
-- Security Hardening — Phase 1 Migration
-- =====================================================

-- 1. جدول تتبع محاولات تسجيل الدخول (Rate Limiting)
CREATE TABLE IF NOT EXISTS login_attempts (
    attempt_id    SERIAL NOT NULL,
    attempt_key   VARCHAR(64)  NOT NULL,
    attempts      SMALLINT NOT NULL DEFAULT 1,
    first_attempt TIMESTAMP WITH TIME ZONE NOT NULL,
    last_attempt  TIMESTAMP WITH TIME ZONE NOT NULL,
    locked_until  TIMESTAMP WITH TIME ZONE NULL DEFAULT NULL,
    PRIMARY KEY (attempt_id),
    UNIQUE (attempt_key)
);

-- 2. إضافة عمود last_ip لجدول users (إن لم يكن موجوداً)
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS last_ip VARCHAR(45) NULL DEFAULT NULL;

-- 3. فهرس على email في users لتسريع Login query
CREATE INDEX IF NOT EXISTS idx_users_email ON users (email);

-- 4. تحديث كلمات المرور التجريبية لتطابق المعيار الجديد (8+ حروف)
-- كلمة المرور الجديدة: Password1  (تُغيّر بعد التطوير)
-- UPDATE users SET password = '$argon2id$...' WHERE ...;
-- يُنفَّذ هذا عبر سكريبت PHP منفصل بعد الـ migration

-- تحقق
SELECT 'login_attempts table ready' AS status;
SELECT 'users.last_ip column added' AS status;

-- idx_users_email already created above