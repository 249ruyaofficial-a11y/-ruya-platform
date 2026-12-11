-- =====================================================
-- Migration 019: API Stability + Rate Limiting Tables
-- =====================================================

-- 1. API token scopes (granular permissions)
ALTER TABLE api_tokens
    ADD COLUMN IF NOT EXISTS scopes TEXT[] NOT NULL DEFAULT ARRAY['*'],
    ADD COLUMN IF NOT EXISTS last_used_at TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS last_used_ip INET;

-- Index on token hash for fast lookup
-- The baseline schema uses is_revoked (not revoked_at). Keep the
-- partial predicate immutable: NOW() is not allowed in an index predicate
-- and token expiry is checked dynamically by the authentication query.
CREATE INDEX IF NOT EXISTS idx_api_tokens_lookup
    ON api_tokens (token_hash)
    WHERE is_revoked = FALSE;

-- 2. API request log (optional — disable in high traffic)
CREATE TABLE IF NOT EXISTS api_request_log (
    id          BIGSERIAL PRIMARY KEY,
    user_id     INTEGER REFERENCES users(user_id) ON DELETE SET NULL,
    method      VARCHAR(10),
    path        VARCHAR(500),
    status_code SMALLINT,
    duration_ms SMALLINT,
    ip          INET,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- Partition by month for large traffic (optional)
CREATE INDEX IF NOT EXISTS idx_api_log_user_time
    ON api_request_log (user_id, created_at DESC);

CREATE INDEX IF NOT EXISTS idx_api_log_path_time
    ON api_request_log (path, created_at DESC);

-- Auto cleanup after 30 days
CREATE OR REPLACE FUNCTION cleanup_api_logs()
RETURNS void LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM api_request_log WHERE created_at < NOW() - INTERVAL '30 days';
END;
$$;

-- 3. Validator rules reference view (for documentation)
CREATE OR REPLACE VIEW v_api_endpoints AS
SELECT
    'GET'    AS method, '/api/v1/courses'        AS path, 'courses.view'   AS permission UNION ALL
SELECT 'POST',          '/api/v1/courses',              'courses.create'   UNION ALL
SELECT 'GET',           '/api/v1/grades',               'grades.view'      UNION ALL
SELECT 'POST',          '/api/v1/grades',               'grades.edit'      UNION ALL
SELECT 'GET',           '/api/v1/users',                'users.view'       UNION ALL
SELECT 'POST',          '/api/v1/users',                'users.create'     UNION ALL
SELECT 'GET',           '/api/v1/notifications',        'authenticated'    UNION ALL
SELECT 'POST',          '/api/v1/notifications',        'admin'            UNION ALL
SELECT 'GET',           '/api/v1/search',               'authenticated'    UNION ALL
SELECT 'GET',           '/api/v1/health',               'public'           UNION ALL
SELECT 'POST',          '/api/v1/auth/login',           'public'           UNION ALL
SELECT 'POST',          '/api/v1/auth/logout',          'authenticated'    UNION ALL
SELECT 'POST',          '/api/v1/auth/refresh',         'authenticated';

COMMENT ON VIEW v_api_endpoints IS 'API endpoint registry — for documentation and testing';

SELECT '019 api stability done' AS status;
