-- =====================================================
-- 026_notification_center.sql — Notification Center
-- =====================================================

-- إضافة حقول مفقودة للجدول الموجود
ALTER TABLE notifications
    ADD COLUMN IF NOT EXISTS archived_at   TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS priority      SMALLINT    NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS expires_at    TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS action_label  VARCHAR(60),
    ADD COLUMN IF NOT EXISTS action_url    VARCHAR(300),
    ADD COLUMN IF NOT EXISTS meta          JSONB;

-- إضافة absence للـ type check
ALTER TABLE notifications
    DROP CONSTRAINT IF EXISTS notifications_type_check;

ALTER TABLE notifications
    ADD CONSTRAINT notifications_type_check
    CHECK (type IN (
        'info','success','warning','grade','assignment',
        'payment','system','absence','exam','announcement'
    ));

-- Indexes للأداء
CREATE INDEX IF NOT EXISTS idx_notifications_user_unread
    ON notifications (user_id, is_read, created_at DESC)
    WHERE is_read = FALSE;

-- Expiration is time-dependent, so NOW() cannot appear in an index predicate.
-- Keep this index limited to the immutable archive state; filter expires_at
-- in notification queries at read time.
CREATE INDEX IF NOT EXISTS idx_notifications_user_active
    ON notifications (user_id, created_at DESC)
    WHERE archived_at IS NULL;

-- تنظيف الإشعارات المنتهية تلقائياً (cron يشغّل هذا)
CREATE OR REPLACE FUNCTION cleanup_expired_notifications()
RETURNS void AS $$
BEGIN
    UPDATE notifications
    SET archived_at = NOW()
    WHERE expires_at < NOW()
      AND archived_at IS NULL;
END;
$$ LANGUAGE plpgsql;
