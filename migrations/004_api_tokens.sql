-- =====================================================
-- Phase 4: REST API Migration
-- =====================================================

-- 1. جدول API Tokens
CREATE TABLE IF NOT EXISTS api_tokens (
    token_id     SERIAL NOT NULL,
    user_id      INTEGER     NOT NULL,
    token_hash   VARCHAR(64)      NOT NULL,
    name         VARCHAR(50)      NOT NULL DEFAULT 'default',
    is_revoked   BOOLEAN       NOT NULL DEFAULT FALSE,
    last_used_at TIMESTAMP WITH TIME ZONE         NULL,
    expires_at   TIMESTAMP WITH TIME ZONE         NOT NULL,
    created_at   TIMESTAMP WITH TIME ZONE         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (token_id),
    UNIQUE (token_hash),
    CONSTRAINT fk_token_user FOREIGN KEY (user_id)
        REFERENCES users(user_id) ON DELETE CASCADE
);

-- 2. تنظيف Tokens منتهية الصلاحية تلقائياً (يُشغَّل بـ cron أسبوعياً)
-- DELETE FROM api_tokens WHERE expires_at < NOW();

-- تحقق
SELECT 'api_tokens table ready' AS status;
