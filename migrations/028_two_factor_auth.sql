-- =====================================================
-- 028_two_factor_auth.sql — Two-Factor Authentication
-- =====================================================

-- إضافة حقل 2FA للمستخدمين
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS mfa_enabled    BOOLEAN     NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS mfa_verified_at TIMESTAMPTZ;

-- سر الـ TOTP لكل مستخدم
CREATE TABLE IF NOT EXISTS user_mfa_secrets (
    user_id         INT         PRIMARY KEY REFERENCES users(user_id) ON DELETE CASCADE,
    secret          VARCHAR(64) NOT NULL,           -- Base32 encoded secret
    algorithm       VARCHAR(10) NOT NULL DEFAULT 'SHA1',
    digits          SMALLINT    NOT NULL DEFAULT 6,
    period          SMALLINT    NOT NULL DEFAULT 30, -- ثانية
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    confirmed_at    TIMESTAMPTZ                     -- NULL = لم يُأكَّد بعد
);

-- Backup codes: تُستخدم مرة واحدة عند فقدان الجهاز
CREATE TABLE IF NOT EXISTS user_mfa_backup_codes (
    code_id         BIGSERIAL   PRIMARY KEY,
    user_id         INT         NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
    code_hash       VARCHAR(64) NOT NULL,           -- SHA256 للكود
    used_at         TIMESTAMPTZ,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_mfa_backup_user
    ON user_mfa_backup_codes (user_id, used_at)
    WHERE used_at IS NULL;

-- جلسات pending 2FA (بعد كلمة المرور قبل الـ OTP)
CREATE TABLE IF NOT EXISTS mfa_pending_sessions (
    session_token   VARCHAR(64) PRIMARY KEY,
    user_id         INT         NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
    ip_address      INET,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    expires_at      TIMESTAMPTZ NOT NULL DEFAULT NOW() + INTERVAL '5 minutes'
);

CREATE INDEX IF NOT EXISTS idx_mfa_pending_expires
    ON mfa_pending_sessions (expires_at);
