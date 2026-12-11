-- =====================================================
-- Migration 021: Password Resets + Security hardening
-- =====================================================

-- Password reset tokens
CREATE TABLE IF NOT EXISTS password_resets (
    id          SERIAL PRIMARY KEY,
    user_id     INTEGER NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
    token_hash  CHAR(64) NOT NULL,  -- SHA-256 hex
    expires_at  TIMESTAMPTZ NOT NULL,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (user_id)  -- one active reset per user
);

-- Expiry is time-dependent; NOW() is not immutable and cannot be
-- used in a PostgreSQL index predicate. Check expires_at in the query.
CREATE INDEX IF NOT EXISTS idx_pr_token
    ON password_resets (token_hash);

-- Auto-cleanup expired tokens
CREATE OR REPLACE FUNCTION cleanup_password_resets()
RETURNS void LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM password_resets WHERE expires_at < NOW() - INTERVAL '1 hour';
END;
$$;

-- Add to run_all_cleanups()
CREATE OR REPLACE FUNCTION run_all_cleanups()
RETURNS TABLE(task TEXT, rows_deleted BIGINT) LANGUAGE plpgsql AS $$
BEGIN
    PERFORM cleanup_activity_logs();     task := 'activity_logs';   rows_deleted := 0; RETURN NEXT;
    PERFORM cleanup_health_logs();       task := 'health_logs';     rows_deleted := 0; RETURN NEXT;
    PERFORM cleanup_job_queue();         task := 'job_queue';       rows_deleted := 0; RETURN NEXT;
    PERFORM cleanup_old_notifications(); task := 'notifications';   rows_deleted := 0; RETURN NEXT;
    PERFORM cleanup_error_log();         task := 'error_log';       rows_deleted := 0; RETURN NEXT;
    PERFORM cleanup_metrics();           task := 'system_metrics';  rows_deleted := 0; RETURN NEXT;
    PERFORM cleanup_api_logs();          task := 'api_logs';        rows_deleted := 0; RETURN NEXT;
    PERFORM cleanup_password_resets();   task := 'password_resets'; rows_deleted := 0; RETURN NEXT;
END;
$$;

-- Update api_endpoints view
CREATE OR REPLACE VIEW v_api_endpoints AS
SELECT 'GET'  AS method, '/api/v1/courses'                   AS path, 'courses.view'    AS permission UNION ALL
SELECT 'POST',            '/api/v1/courses',                           'courses.create'  UNION ALL
SELECT 'GET',             '/api/v1/grades',                            'grades.view'     UNION ALL
SELECT 'POST',            '/api/v1/grades',                            'grades.edit'     UNION ALL
SELECT 'GET',             '/api/v1/users',                             'users.view'      UNION ALL
SELECT 'POST',            '/api/v1/users',                             'users.create'    UNION ALL
SELECT 'GET',             '/api/v1/notifications',                     'authenticated'   UNION ALL
SELECT 'POST',            '/api/v1/notifications',                     'admin'           UNION ALL
SELECT 'GET',             '/api/v1/search',                            'authenticated'   UNION ALL
SELECT 'GET',             '/api/v1/health',                            'public'          UNION ALL
SELECT 'GET',             '/api/v1/monitor',                           'admin'           UNION ALL
SELECT 'GET',             '/api/v1/audit',                             'admin'           UNION ALL
SELECT 'POST',            '/api/v1/upload',                            'authenticated'   UNION ALL
SELECT 'POST',            '/api/v1/auth/login',                        'public'          UNION ALL
SELECT 'POST',            '/api/v1/auth/logout',                       'authenticated'   UNION ALL
SELECT 'POST',            '/api/v1/auth/refresh',                      'authenticated'   UNION ALL
SELECT 'GET',             '/api/v1/auth/me',                           'authenticated'   UNION ALL
SELECT 'POST',            '/api/v1/auth/forgot-password',              'public'          UNION ALL
SELECT 'POST',            '/api/v1/auth/reset-password',               'public';

SELECT '021 password resets done' AS status;

-- Username uniqueness constraint (if not exists)
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conname = 'users_username_key'
          AND conrelid = 'users'::regclass
    ) THEN
        ALTER TABLE users ADD CONSTRAINT users_username_key UNIQUE (username);
    END IF;
END;
$$;

-- Case-insensitive email uniqueness
CREATE UNIQUE INDEX IF NOT EXISTS idx_users_email_ci
    ON users (LOWER(email))
    WHERE deleted_at IS NULL;
