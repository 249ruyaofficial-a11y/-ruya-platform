-- =====================================================
-- Migration 016: Health Check Table + Cleanup Jobs
-- =====================================================

-- Health check log (optional — stores last ping results)
CREATE TABLE IF NOT EXISTS system_health (
    id         SERIAL PRIMARY KEY,
    service    VARCHAR(50) NOT NULL,
    status     VARCHAR(20) NOT NULL DEFAULT 'ok' CHECK (status IN ('ok','degraded','down')),
    latency_ms INTEGER,
    checked_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_health_service_time
    ON system_health(service, checked_at DESC);

-- Auto-cleanup old health records (keep 7 days)
CREATE OR REPLACE FUNCTION cleanup_health_logs()
RETURNS void LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM system_health WHERE checked_at < NOW() - INTERVAL '7 days';
END;
$$;

-- Activity log cleanup (keep 90 days)
CREATE OR REPLACE FUNCTION cleanup_activity_logs()
RETURNS void LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM activity_log WHERE created_at < NOW() - INTERVAL '90 days';
END;
$$;

-- Job queue cleanup (keep done/failed 30 days)
CREATE OR REPLACE FUNCTION cleanup_job_queue()
RETURNS void LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM job_queue
    WHERE status IN ('done','failed')
      AND finished_at < NOW() - INTERVAL '30 days';
END;
$$;

COMMENT ON TABLE system_health IS 'Health check results for monitoring dashboard';
