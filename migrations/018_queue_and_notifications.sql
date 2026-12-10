-- =====================================================
-- Migration 018: Queue + Notifications improvements
-- =====================================================

-- 1. Add queue priority column to job_queue
ALTER TABLE job_queue
    ADD COLUMN IF NOT EXISTS queue VARCHAR(20) NOT NULL DEFAULT 'default'
        CHECK (queue IN ('high','default','low'));

CREATE INDEX IF NOT EXISTS idx_job_queue_priority
    ON job_queue (queue, run_at ASC)
    WHERE status = 'pending';

-- 2. Add read_at to notifications
ALTER TABLE notifications
    ADD COLUMN IF NOT EXISTS read_at TIMESTAMPTZ DEFAULT NULL;

-- Partial index for unread (optimizes unreadCount query)
CREATE INDEX IF NOT EXISTS idx_notif_unread_uid
    ON notifications (user_id, notification_id DESC)
    WHERE is_read = FALSE;

-- 3. Add link column if missing
ALTER TABLE notifications
    ADD COLUMN IF NOT EXISTS link TEXT DEFAULT '';

-- 4. ON CONFLICT safeguard for duplicate notification inserts
-- (BroadcastJob uses ON CONFLICT DO NOTHING)
-- Unique constraint: user+title+created_at (same second)
-- Too strict — we don't add it; ON CONFLICT DO NOTHING is safe enough

-- 5. Cleanup policy — auto-delete old read notifications (90d)
CREATE OR REPLACE FUNCTION cleanup_old_notifications()
RETURNS void LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM notifications
    WHERE is_read = TRUE
      AND read_at < NOW() - INTERVAL '90 days';

    DELETE FROM notifications
    WHERE is_read = FALSE
      AND created_at < NOW() - INTERVAL '180 days';
END;
$$;

-- 6. Stats view for queue monitoring
CREATE OR REPLACE VIEW v_queue_stats AS
SELECT
    queue,
    COUNT(*) FILTER (WHERE status='pending')    AS pending,
    COUNT(*) FILTER (WHERE status='processing') AS processing,
    COUNT(*) FILTER (WHERE status='failed')     AS failed,
    COUNT(*) FILTER (WHERE status='done'
        AND finished_at > NOW() - INTERVAL '1 hour') AS done_last_hour,
    AVG(EXTRACT(EPOCH FROM (finished_at - started_at)))
        FILTER (WHERE status='done' AND finished_at > NOW() - INTERVAL '1 hour') AS avg_duration_sec
FROM job_queue
GROUP BY queue;

SELECT '018 queue and notifications done' AS status;
