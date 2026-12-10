-- =====================================================
-- Migration 020: Monitoring + Audit Improvements
-- =====================================================

-- 1. pg_stat_statements (for slow query monitoring)
CREATE EXTENSION IF NOT EXISTS pg_stat_statements;

-- 2. Improve activity_log for audit API
ALTER TABLE activity_log
    ADD COLUMN IF NOT EXISTS ip_address  INET,
    ADD COLUMN IF NOT EXISTS user_agent  TEXT,
    ADD COLUMN IF NOT EXISTS extra_data  JSONB DEFAULT '{}';

-- Indexes for audit API filters
CREATE INDEX IF NOT EXISTS idx_al_action_time
    ON activity_log (action, created_at DESC);

CREATE INDEX IF NOT EXISTS idx_al_entity
    ON activity_log (entity_type, entity_id, created_at DESC);

CREATE INDEX IF NOT EXISTS idx_al_ip
    ON activity_log (ip_address, created_at DESC)
    WHERE ip_address IS NOT NULL;

-- GIN index for extra_data JSONB search
CREATE INDEX IF NOT EXISTS idx_al_extra_gin
    ON activity_log USING GIN (extra_data)
    WHERE extra_data != '{}';

-- 3. Error tracking table (for monitor endpoint)
CREATE TABLE IF NOT EXISTS error_log (
    id          BIGSERIAL PRIMARY KEY,
    level       VARCHAR(20) NOT NULL DEFAULT 'error',
    message     TEXT NOT NULL,
    context     JSONB DEFAULT '{}',
    request_id  VARCHAR(32),
    user_id     INTEGER REFERENCES users(user_id) ON DELETE SET NULL,
    ip          INET,
    uri         TEXT,
    resolved    BOOLEAN NOT NULL DEFAULT FALSE,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_error_log_time
    ON error_log (created_at DESC)
    WHERE resolved = FALSE;

CREATE INDEX IF NOT EXISTS idx_error_log_level
    ON error_log (level, created_at DESC)
    WHERE resolved = FALSE;

-- Auto-cleanup: keep 90 days
CREATE OR REPLACE FUNCTION cleanup_error_log()
RETURNS void LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM error_log WHERE created_at < NOW() - INTERVAL '90 days';
END;
$$;

-- 4. System metrics snapshots (for trend charts)
CREATE TABLE IF NOT EXISTS system_metrics (
    id               SERIAL PRIMARY KEY,
    metric           VARCHAR(50) NOT NULL,
    value            NUMERIC(12, 2) NOT NULL,
    labels           JSONB DEFAULT '{}',
    recorded_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_metrics_metric_time
    ON system_metrics (metric, recorded_at DESC);

-- Cleanup old metrics after 30 days
CREATE OR REPLACE FUNCTION cleanup_metrics()
RETURNS void LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM system_metrics WHERE recorded_at < NOW() - INTERVAL '30 days';
END;
$$;

-- 5. Update cleanup_job_queue to also clean error_log + metrics
CREATE OR REPLACE FUNCTION run_all_cleanups()
RETURNS TABLE(task TEXT, rows_deleted BIGINT) LANGUAGE plpgsql AS $$
DECLARE v_count BIGINT;
BEGIN
    PERFORM cleanup_activity_logs();      task := 'activity_logs';   rows_deleted := 0; RETURN NEXT;
    PERFORM cleanup_health_logs();        task := 'health_logs';      rows_deleted := 0; RETURN NEXT;
    PERFORM cleanup_job_queue();          task := 'job_queue';        rows_deleted := 0; RETURN NEXT;
    PERFORM cleanup_old_notifications();  task := 'notifications';    rows_deleted := 0; RETURN NEXT;
    PERFORM cleanup_error_log();          task := 'error_log';        rows_deleted := 0; RETURN NEXT;
    PERFORM cleanup_metrics();            task := 'system_metrics';   rows_deleted := 0; RETURN NEXT;
    PERFORM cleanup_api_logs();           task := 'api_logs';         rows_deleted := 0; RETURN NEXT;
END;
$$;

-- Cron entry for cleanup: 0 2 * * * psql -c "SELECT run_all_cleanups();"

SELECT '020 monitoring done' AS status;
