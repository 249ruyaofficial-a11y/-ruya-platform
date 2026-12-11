-- =====================================================
-- Phase 12: PostgreSQL Performance Tuning
-- EXPLAIN hints, statistics, autovacuum, connection notes
-- =====================================================

-- ══════════════════════════════════════════════════
-- 1. Statistics target — للأعمدة ذات القيم المتنوعة
-- يُحسّن تقديرات query planner
-- ══════════════════════════════════════════════════

-- عمود category في courses — قيم محدودة لكن مهمة للـ planner
ALTER TABLE courses     ALTER COLUMN category        SET STATISTICS 200;
ALTER TABLE courses     ALTER COLUMN level           SET STATISTICS 100;
ALTER TABLE courses     ALTER COLUMN is_published    SET STATISTICS 100;

-- عمود status في attendance — 4 قيم فقط
ALTER TABLE attendance  ALTER COLUMN status          SET STATISTICS 100;

-- عمود grade_type في grades
ALTER TABLE grades      ALTER COLUMN grade_type      SET STATISTICS 100;

-- عمود role_in_inst في institution_users
ALTER TABLE institution_users ALTER COLUMN role_in_inst SET STATISTICS 100;

-- عمود role_id في users — 7 قيم
ALTER TABLE users       ALTER COLUMN role_id         SET STATISTICS 100;

-- ══════════════════════════════════════════════════
-- 2. ANALYZE — تحديث statistics فوراً بعد migration
-- ══════════════════════════════════════════════════
ANALYZE courses;
ANALYZE users;
ANALYZE enrollments;
ANALYZE grades;
ANALYZE attendance;
ANALYZE lesson_progress;
ANALYZE quiz_attempts;
ANALYZE notifications;

-- ══════════════════════════════════════════════════
-- 3. Autovacuum tuning للجداول عالية الكتابة
-- ══════════════════════════════════════════════════

-- lesson_progress: كتابة مستمرة (كل مشاهدة درس)
ALTER TABLE lesson_progress SET (
    autovacuum_vacuum_scale_factor     = 0.05,   -- vacuum بعد 5% تغيير (بدل 20%)
    autovacuum_analyze_scale_factor    = 0.02,
    autovacuum_vacuum_cost_delay       = 2
);

-- attendance: كتابة يومية بالجملة
ALTER TABLE attendance SET (
    autovacuum_vacuum_scale_factor     = 0.05,
    autovacuum_analyze_scale_factor    = 0.02
);

-- notifications: كتابة وقراءة مستمرة + updates (is_read)
ALTER TABLE notifications SET (
    autovacuum_vacuum_scale_factor     = 0.05,
    autovacuum_analyze_scale_factor    = 0.02,
    autovacuum_vacuum_cost_delay       = 2
);

-- activity_log: append-only (insert فقط) — relax vacuum
ALTER TABLE activity_log SET (
    autovacuum_vacuum_scale_factor     = 0.20,
    autovacuum_analyze_scale_factor    = 0.10
);

-- quiz_attempts: كتابة عند الامتحانات فقط
ALTER TABLE quiz_attempts SET (
    autovacuum_vacuum_scale_factor     = 0.10,
    autovacuum_analyze_scale_factor    = 0.05
);

-- ══════════════════════════════════════════════════
-- 4. CLUSTER hints — للجداول ذات sequential access
-- يُعيد ترتيب الجدول فيزيائياً حسب index
-- يُنفَّذ يدوياً (يقفل الجدول)
-- ══════════════════════════════════════════════════

-- CLUSTER enrollments      USING idx_enrollments_course;
-- CLUSTER lesson_progress  USING idx_lp_student_lesson;
-- CLUSTER attendance       USING idx_att_student_date;
-- CLUSTER grades           USING idx_grades_student_course;
-- (uncomment و نفّذها في maintenance window)

-- ══════════════════════════════════════════════════
-- 5. pg_stat_statements — تتبع الـ queries البطيئة
-- ══════════════════════════════════════════════════
CREATE EXTENSION IF NOT EXISTS pg_stat_statements;

-- لعرض أبطأ 10 queries:
-- SELECT query, calls, total_exec_time/calls AS avg_ms,
--        rows/calls AS avg_rows
-- FROM pg_stat_statements
-- ORDER BY total_exec_time DESC
-- LIMIT 10;

-- ══════════════════════════════════════════════════
-- 6. Connection pooling view — لمراقبة الاتصالات
-- ══════════════════════════════════════════════════
CREATE OR REPLACE VIEW v_connection_stats AS
SELECT
    state,
    COUNT(*)                        AS connections,
    MAX(EXTRACT(EPOCH FROM (NOW() - query_start))::int) AS longest_query_sec
FROM pg_stat_activity
WHERE datname = current_database()
GROUP BY state;

-- ══════════════════════════════════════════════════
-- 7. Bloat check view — لمراقبة table bloat
-- ══════════════════════════════════════════════════
CREATE OR REPLACE VIEW v_table_sizes AS
SELECT
    schemaname,
    tablename,
    pg_size_pretty(pg_total_relation_size(schemaname||'.'||tablename)) AS total_size,
    pg_size_pretty(pg_relation_size(schemaname||'.'||tablename))       AS table_size,
    pg_size_pretty(
        pg_total_relation_size(schemaname||'.'||tablename) -
        pg_relation_size(schemaname||'.'||tablename)
    )                                                                   AS index_size,
    n_dead_tup,
    n_live_tup,
    CASE WHEN n_live_tup > 0
         THEN ROUND(n_dead_tup::numeric / n_live_tup * 100, 1)
         ELSE 0
    END                                                                 AS dead_pct
FROM pg_stat_user_tables AS stats
JOIN pg_tables AS tbl
  ON tbl.schemaname = stats.schemaname
 AND tbl.tablename = stats.relname
WHERE stats.schemaname = 'public'
ORDER BY pg_total_relation_size(stats.schemaname||'.'||stats.relname) DESC;

-- ══════════════════════════════════════════════════
-- 8. Slow query log — تفعيل في postgresql.conf
-- ══════════════════════════════════════════════════
-- أضف في postgresql.conf:
--   log_min_duration_statement = 500   # log queries > 500ms
--   log_checkpoints             = on
--   log_connections             = off  # كثير جداً في production
--   log_lock_waits              = on
--   deadlock_timeout            = 1s
--   track_activity_query_size   = 2048

-- ══════════════════════════════════════════════════
-- 9. Memory settings (في postgresql.conf)
-- حسب RAM المتاح للخادم
-- ══════════════════════════════════════════════════
-- لخادم 4GB RAM:
--   shared_buffers          = 1GB          # 25% من RAM
--   effective_cache_size    = 3GB          # 75% من RAM
--   work_mem                = 32MB         # per sort/hash
--   maintenance_work_mem    = 256MB        # للـ VACUUM/INDEX
--   wal_buffers             = 16MB
--   checkpoint_completion_target = 0.9
--   random_page_cost        = 1.1         # إذا كان SSD
--   effective_io_concurrency = 200        # للـ SSD

-- لخادم 2GB RAM:
--   shared_buffers          = 512MB
--   effective_cache_size    = 1536MB
--   work_mem                = 16MB
--   maintenance_work_mem    = 128MB

-- ══════════════════════════════════════════════════
-- 10. Index usage monitoring view
-- ══════════════════════════════════════════════════
CREATE OR REPLACE VIEW v_unused_indexes AS
SELECT
    schemaname,
    tablename,
    indexname,
    pg_size_pretty(pg_relation_size(indexrelid)) AS index_size,
    idx_scan                                      AS times_used,
    idx_tup_read,
    idx_tup_fetch
FROM pg_stat_user_indexes
WHERE idx_scan = 0
  AND indexrelid NOT IN (
      SELECT conindid FROM pg_constraint WHERE contype IN ('p','u')
  )
ORDER BY pg_relation_size(indexrelid) DESC;

-- لعرض الـ indexes غير المستخدمة:
-- SELECT * FROM v_unused_indexes;
-- يُستخدم بعد 2-4 أسابيع من الـ production لتنظيف indexes زائدة

SELECT 'Phase 12 performance tuning complete' AS status;
