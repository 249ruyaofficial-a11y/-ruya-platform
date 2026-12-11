-- =====================================================
-- Migration 015: Security & Performance Hardening
-- =====================================================

-- 1. Better index for login_attempts (used heavily by RateLimiter)
CREATE INDEX IF NOT EXISTS idx_login_attempts_key_locked
    ON login_attempts(attempt_key, locked_until)
    WHERE locked_until IS NOT NULL;

-- 2. Partial index for active users (most queries filter is_active=true)
CREATE INDEX IF NOT EXISTS idx_users_email_active
    ON users(email)
    WHERE is_active = TRUE;

-- 3. Session cleanup function
CREATE OR REPLACE FUNCTION cleanup_expired_sessions()
RETURNS INTEGER LANGUAGE plpgsql AS $$
DECLARE deleted INTEGER;
BEGIN
    DELETE FROM login_attempts
    WHERE locked_until IS NOT NULL
      AND locked_until < NOW() - INTERVAL '1 day';
    GET DIAGNOSTICS deleted = ROW_COUNT;
    RETURN deleted;
END;
$$;

-- 4. Composite index for notifications (user dashboard query)
CREATE INDEX IF NOT EXISTS idx_notifications_user_read
    ON notifications(user_id, is_read, created_at DESC)
    WHERE is_read = FALSE;

-- 5. Index for job_queue worker query
CREATE INDEX IF NOT EXISTS idx_job_pending
    ON job_queue(run_at ASC)
    WHERE status = 'pending';

-- 6. Row-level security prep for multi-tenant
ALTER TABLE courses    ENABLE ROW LEVEL SECURITY;
ALTER TABLE users      ENABLE ROW LEVEL SECURITY;

-- Default permissive policy (app-level enforced via institution_id)
-- Fine-grained policies applied per deployment
DO $
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_policies
        WHERE schemaname = current_schema()
          AND tablename = 'courses'
          AND policyname = 'courses_app_access'
    ) THEN
        CREATE POLICY courses_app_access ON courses
            USING (true); -- legacy app-enforced access; not a tenant boundary
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM pg_policies
        WHERE schemaname = current_schema()
          AND tablename = 'users'
          AND policyname = 'users_app_access'
    ) THEN
        CREATE POLICY users_app_access ON users
            USING (true); -- legacy app-enforced access; not a tenant boundary
    END IF;
END
$;

COMMENT ON FUNCTION cleanup_expired_sessions IS 'Call periodically to clean rate limit records';
