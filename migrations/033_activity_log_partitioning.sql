-- =====================================================
-- Migration 033: activity_log — Native Range Partitioning
-- =====================================================
-- ⚠️ ملاحظة تشغيلية: PostgreSQL لا يدعم تحويل جدول عادي إلى partitioned
-- في مكانه — الخطوة 3 (INSERT..SELECT) تنسخ كامل الجدول القديم دفعة
-- واحدة. لجدول إنتاج ضخم، شغّلها على دفعات خارج migrate.php العادية.
-- الجدول القديم يبقى محفوظاً باسم activity_log_legacy ولا يُحذف هنا.
-- =====================================================

ALTER TABLE activity_log RENAME TO activity_log_legacy;

-- log_id يُعاد استخدام نفس sequence القديم (activity_log_log_id_seq —
-- اسم الـ sequence لا يتغيّر تلقائياً عند ALTER TABLE...RENAME).
CREATE TABLE activity_log (
    log_id          BIGINT NOT NULL DEFAULT nextval('activity_log_log_id_seq'),
    user_id         INT,
    -- v18 fix: institution_id لم يكن موجوداً إطلاقاً رغم أن
    -- AdminController::getActivityLogs() يفلتر عليه لأي دور غير Owner.
    institution_id  INT,
    action          VARCHAR(255) NOT NULL,
    entity_type     VARCHAR(100),
    entity_id       INT,
    -- Keep the baseline VARCHAR(50) type to preserve historical values and app compatibility.
    ip_address      VARCHAR(50),
    user_agent      TEXT,
    session_id      VARCHAR(128),
    method          VARCHAR(10),
    endpoint        VARCHAR(255),
    metadata        JSONB,
    extra_data      JSONB DEFAULT '{}',
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE SET NULL,
    FOREIGN KEY (institution_id) REFERENCES institutions(institution_id) ON DELETE SET NULL,
    PRIMARY KEY (log_id, created_at)
) PARTITION BY RANGE (created_at);

ALTER SEQUENCE activity_log_log_id_seq OWNED BY activity_log.log_id;

COMMENT ON TABLE activity_log IS
    'Partitioned by created_at (monthly). Historical pre-partitioning rows live in activity_log_legacy.';

CREATE TABLE activity_log_default PARTITION OF activity_log DEFAULT;

CREATE OR REPLACE FUNCTION activity_log_ensure_partition(p_month DATE)
RETURNS void LANGUAGE plpgsql AS $$
DECLARE
    v_start   DATE := date_trunc('month', p_month)::date;
    v_end     DATE := (date_trunc('month', p_month) + INTERVAL '1 month')::date;
    v_name    TEXT := 'activity_log_' || to_char(v_start, 'YYYY_MM');
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_class WHERE relname = v_name
    ) THEN
        EXECUTE format(
            'CREATE TABLE %I PARTITION OF activity_log FOR VALUES FROM (%L) TO (%L)',
            v_name, v_start, v_end
        );
    END IF;
END;
$$;

DO $$
DECLARE i INT;
BEGIN
    FOR i IN -3..3 LOOP
        PERFORM activity_log_ensure_partition(
            (date_trunc('month', CURRENT_DATE) + (i || ' month')::interval)::date
        );
    END LOOP;
END;
$$;

CREATE OR REPLACE FUNCTION activity_log_ensure_future_partitions()
RETURNS void LANGUAGE plpgsql AS $$
DECLARE i INT;
BEGIN
    FOR i IN 0..3 LOOP
        PERFORM activity_log_ensure_partition(
            (date_trunc('month', CURRENT_DATE) + (i || ' month')::interval)::date
        );
    END LOOP;
END;
$$;

INSERT INTO activity_log
    (log_id, user_id, action, entity_type, entity_id, ip_address, user_agent, extra_data, created_at)
SELECT
    log_id, user_id, action, entity_type, entity_id, ip_address, user_agent,
    COALESCE(extra_data, '{}'::jsonb), created_at
FROM activity_log_legacy;

SELECT setval(
    'activity_log_log_id_seq',
    GREATEST((SELECT COALESCE(MAX(log_id), 0) FROM activity_log), 1)
);

REVOKE DELETE ON activity_log FROM ruya_app;
REVOKE UPDATE ON activity_log FROM ruya_app;

CREATE INDEX idx_al_user_time_partitioned    ON activity_log (user_id, created_at DESC);
CREATE INDEX idx_al_action_time_partitioned  ON activity_log (action, created_at DESC);
CREATE INDEX idx_al_entity_partitioned       ON activity_log (entity_type, entity_id, created_at DESC);
CREATE INDEX idx_al_institution_partitioned  ON activity_log (institution_id, created_at DESC)
    WHERE institution_id IS NOT NULL;
CREATE INDEX idx_al_ip_partitioned           ON activity_log (ip_address, created_at DESC)
    WHERE ip_address IS NOT NULL;
CREATE INDEX idx_al_extra_gin_partitioned    ON activity_log USING GIN (extra_data)
    WHERE extra_data != '{}';

CREATE OR REPLACE FUNCTION cleanup_activity_logs()
RETURNS void LANGUAGE plpgsql AS $$
DECLARE
    v_part      RECORD;
    v_cutoff    DATE := (date_trunc('month', CURRENT_DATE) - INTERVAL '3 months')::date;
    v_prefix    TEXT := 'activity_log_';
BEGIN
    PERFORM activity_log_ensure_future_partitions();

    FOR v_part IN
        SELECT c.relname
        FROM pg_inherits i
        JOIN pg_class c       ON c.oid = i.inhrelid
        JOIN pg_class parent  ON parent.oid = i.inhparent
        WHERE parent.relname = 'activity_log'
          AND c.relname LIKE v_prefix || '20__\_%' ESCAPE '\'
    LOOP
        IF to_date(right(v_part.relname, 7), 'YYYY_MM') < v_cutoff THEN
            EXECUTE format('DROP TABLE IF EXISTS %I', v_part.relname);
        END IF;
    END LOOP;
END;
$$;

SELECT '033 activity_log partitioning done' AS status;
