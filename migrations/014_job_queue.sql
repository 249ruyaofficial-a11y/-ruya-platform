-- =====================================================
-- Migration 014: Job Queue Table
-- =====================================================
CREATE TABLE IF NOT EXISTS job_queue (
    id          BIGSERIAL PRIMARY KEY,
    job_class   VARCHAR(255)    NOT NULL,
    payload     JSONB           NOT NULL DEFAULT '{}',
    status      VARCHAR(20)     NOT NULL DEFAULT 'pending'
                    CHECK (status IN ('pending','processing','done','failed')),
    attempts    SMALLINT        NOT NULL DEFAULT 0,
    error       TEXT,
    run_at      TIMESTAMPTZ     NOT NULL DEFAULT NOW(),
    started_at  TIMESTAMPTZ,
    finished_at TIMESTAMPTZ,
    created_at  TIMESTAMPTZ     NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_job_queue_status_run ON job_queue(status, run_at)
    WHERE status IN ('pending','processing');

COMMENT ON TABLE job_queue IS 'Async job queue for emails, notifications, heavy tasks';
