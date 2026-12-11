-- =====================================================
-- 036_job_queue_tenant_ownership.sql
-- Align the database fallback queue schema with JobQueue.
-- Tenant ownership is stored explicitly as well as in the
-- serialized payload so operational queries can enforce scope.
-- =====================================================

ALTER TABLE job_queue
    ADD COLUMN IF NOT EXISTS queue VARCHAR(20) NOT NULL DEFAULT 'default';

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conname = 'job_queue_queue_check'
          AND conrelid = 'job_queue'::regclass
    ) THEN
        ALTER TABLE job_queue
            ADD CONSTRAINT job_queue_queue_check
            CHECK (queue IN ('high', 'default', 'low'));
    END IF;
END
$$;

ALTER TABLE job_queue
    ADD COLUMN IF NOT EXISTS institution_id INT
    REFERENCES institutions(institution_id) ON DELETE SET NULL;

-- Backfill tenant ownership from existing serialized payloads only
-- when the value is a valid positive integer.
UPDATE job_queue
SET institution_id = (payload->>'institution_id')::INT
WHERE institution_id IS NULL
  AND payload ? 'institution_id'
  AND (payload->>'institution_id') ~ '^[1-9][0-9]*

CREATE INDEX IF NOT EXISTS idx_job_queue_tenant_status_run
    ON job_queue (institution_id, status, run_at)
    WHERE institution_id IS NOT NULL
      AND status IN ('pending', 'processing');

SELECT 'Migration 036 complete: queue schema aligned with tenant-aware JobQueue' AS status;

  -- Bound the cast to PostgreSQL INT before converting; arbitrary JSON
  -- payloads must not be able to abort the migration with integer overflow.
  AND (payload->>'institution_id')::NUMERIC <= 2147483647;

CREATE INDEX IF NOT EXISTS idx_job_queue_tenant_status_run
    ON job_queue (institution_id, status, run_at)
    WHERE institution_id IS NOT NULL
      AND status IN ('pending', 'processing');

SELECT 'Migration 036 complete: queue schema aligned with tenant-aware JobQueue' AS status;
