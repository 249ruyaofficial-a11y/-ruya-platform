-- =====================================================
-- Migration 017: Query Optimization + Missing Indexes
-- PostgreSQL-native: covers queries found in Controllers
-- =====================================================

-- ═══════════════════════════════════════════════════
-- 1. Missing composite indexes (found in Controllers)
-- ═══════════════════════════════════════════════════

-- ParentController::getChildren() — joins parent_student + users
CREATE INDEX IF NOT EXISTS idx_ps_parent_student
    ON parent_student (parent_id, student_id);

-- ParentController::getChildCourses() — nested progress query
-- lesson_progress: student + completed (hot path)
CREATE INDEX IF NOT EXISTS idx_lp_student_completed
    ON lesson_progress (student_id, completed)
    INCLUDE (lesson_id)
    WHERE completed = TRUE;

-- ParentController::getChildAttendance() — last 30 days filter
CREATE INDEX IF NOT EXISTS idx_att_student_date_range
    ON attendance (student_id, attendance_date DESC)
    INCLUDE (status);

-- InstitutionController::getTeachers() — correlated subquery
CREATE INDEX IF NOT EXISTS idx_courses_instructor_inst
    ON courses (instructor_id, institution_id)
    WHERE deleted_at IS NULL;

-- InstitutionController::getReceipts() — uploaded_at sort
CREATE INDEX IF NOT EXISTS idx_pr_inst_uploaded
    ON payment_receipts (institution_id, uploaded_at DESC)
    INCLUDE (student_id, status, amount);

-- InstitutionController::getPendingRequests()
CREATE INDEX IF NOT EXISTS idx_sr_inst_created
    ON student_requests (institution_id, created_at DESC)
    INCLUDE (student_id, status, type);

-- TeacherController::getMyStudents() — aggregated join
CREATE INDEX IF NOT EXISTS idx_enrollments_course_student
    ON enrollments (course_id, student_id)
    INCLUDE (enrolled_at, payment_status);

-- TeacherController::getCourseStudents() — attendance lookup
CREATE INDEX IF NOT EXISTS idx_att_student_course_date
    ON attendance (student_id, course_id, date)
    INCLUDE (status);

-- AdminController::getActivityLogs() — user + time sort
CREATE INDEX IF NOT EXISTS idx_al_user_created
    ON activity_log (user_id, created_at DESC)
    INCLUDE (action, entity_type, entity_id);

-- ═══════════════════════════════════════════════════
-- 2. Full-Text Search — Arabic + English
-- ═══════════════════════════════════════════════════

-- Enable extensions
CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE EXTENSION IF NOT EXISTS unaccent;

-- Arabic-compatible text search config (uses simple tokenizer)
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_ts_config WHERE cfgname = 'arabic_simple'
    ) THEN
        CREATE TEXT SEARCH CONFIGURATION arabic_simple (COPY = simple);
        ALTER TEXT SEARCH CONFIGURATION arabic_simple
            ALTER MAPPING FOR word, asciiword
            WITH unaccent, simple;
    END IF;
END;
$$;

-- courses FTS vector (title + description + tags)
ALTER TABLE courses
    ADD COLUMN IF NOT EXISTS fts_vector tsvector
    GENERATED ALWAYS AS (
        setweight(to_tsvector('simple', COALESCE(title, '')), 'A') ||
        setweight(to_tsvector('simple', COALESCE(description, '')), 'B') ||
        setweight(to_tsvector('simple', COALESCE(tags::text, '')), 'C')
    ) STORED;

CREATE INDEX IF NOT EXISTS idx_courses_fts
    ON courses USING GIN (fts_vector);

-- Trigram index for LIKE '%...%' on courses (fallback)
CREATE INDEX IF NOT EXISTS idx_courses_title_trgm
    ON courses USING GIN (title gin_trgm_ops);

CREATE INDEX IF NOT EXISTS idx_courses_desc_trgm
    ON courses USING GIN (description gin_trgm_ops);

-- users FTS (username + email)
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS fts_vector tsvector
    GENERATED ALWAYS AS (
        setweight(to_tsvector('simple', COALESCE(username, '')), 'A') ||
        setweight(to_tsvector('simple', COALESCE(email, '')), 'B') ||
        setweight(to_tsvector('simple', COALESCE(full_name, '')), 'A')
    ) STORED;

CREATE INDEX IF NOT EXISTS idx_users_fts_v2
    ON users USING GIN (fts_vector);

-- announcements FTS
ALTER TABLE announcements
    ADD COLUMN IF NOT EXISTS fts_vector tsvector
    GENERATED ALWAYS AS (
        setweight(to_tsvector('simple', COALESCE(title, '')), 'A') ||
        setweight(to_tsvector('simple', COALESCE(content, '')), 'B')
    ) STORED;

CREATE INDEX IF NOT EXISTS idx_ann_fts
    ON announcements USING GIN (fts_vector);

-- ═══════════════════════════════════════════════════
-- 3. Search helper function — unified search
-- Returns ranked results across courses + users + announcements
-- ═══════════════════════════════════════════════════

CREATE OR REPLACE FUNCTION fn_search(
    p_query     TEXT,
    p_types     TEXT[]  DEFAULT ARRAY['courses','users','announcements'],
    p_inst_id   INTEGER DEFAULT NULL,
    p_limit     INTEGER DEFAULT 20
)
RETURNS TABLE (
    entity_type TEXT,
    entity_id   INTEGER,
    title       TEXT,
    subtitle    TEXT,
    url         TEXT,
    rank        FLOAT4
) LANGUAGE plpgsql AS $$
DECLARE
    v_tsq tsquery;
BEGIN
    -- Convert to tsquery — handle partial input
    BEGIN
        v_tsq := plainto_tsquery('simple', p_query);
    EXCEPTION WHEN others THEN
        v_tsq := NULL;
    END;

    IF v_tsq IS NULL OR p_query = '' THEN
        RETURN;
    END IF;

    IF 'courses' = ANY(p_types) THEN
        RETURN QUERY
        SELECT
            'course'::TEXT,
            c.course_id,
            c.title,
            COALESCE(u.username, '') AS subtitle,
            ('/course_detail.php?id=' || c.course_id)::TEXT,
            ts_rank_cd(c.fts_vector, v_tsq)::FLOAT4
        FROM courses c
        JOIN users u ON c.instructor_id = u.user_id
        WHERE c.fts_vector @@ v_tsq
          AND c.is_published = TRUE
          AND c.deleted_at IS NULL
          AND (p_inst_id IS NULL OR c.institution_id = p_inst_id)
        ORDER BY ts_rank_cd(c.fts_vector, v_tsq) DESC
        LIMIT p_limit;
    END IF;

    IF 'users' = ANY(p_types) THEN
        RETURN QUERY
        SELECT
            'user'::TEXT,
            u2.user_id,
            u2.username,
            CASE WHEN p_inst_id IS NULL THEN u2.email ELSE ''::TEXT END,
            ('#')::TEXT,
            ts_rank_cd(u2.fts_vector, v_tsq)::FLOAT4
        FROM users u2
        WHERE u2.fts_vector @@ v_tsq
          AND u2.is_active = TRUE
          AND u2.deleted_at IS NULL
          -- Institution-scoped searches must not return users who are
          -- not members of the requested institution. EXISTS avoids
          -- duplicate user rows when membership data is inconsistent.
          AND (
              p_inst_id IS NULL
              OR EXISTS (
                  SELECT 1
                  FROM institution_users iu
                  WHERE iu.user_id = u2.user_id
                    AND iu.institution_id = p_inst_id
              )
          )
        ORDER BY ts_rank_cd(u2.fts_vector, v_tsq) DESC
        LIMIT p_limit;
    END IF;

    IF 'announcements' = ANY(p_types) THEN
        RETURN QUERY
        SELECT
            'announcement'::TEXT,
            a.announcement_id,
            a.title,
            LEFT(a.content, 80),
            ('#')::TEXT,
            ts_rank_cd(a.fts_vector, v_tsq)::FLOAT4
        FROM announcements a
        WHERE a.fts_vector @@ v_tsq
          AND (p_inst_id IS NULL OR a.institution_id = p_inst_id OR a.institution_id IS NULL)
        ORDER BY ts_rank_cd(a.fts_vector, v_tsq) DESC
        LIMIT p_limit;
    END IF;
END;
$$;

-- ═══════════════════════════════════════════════════
-- 4. Pagination helper — keyset (no OFFSET for large pages)
-- ═══════════════════════════════════════════════════

-- Courses pagination — keyset by created_at + course_id
-- Usage: WHERE (created_at, course_id) < (?, ?) ORDER BY created_at DESC, course_id DESC
-- Much faster than OFFSET for page 50+
-- Note: This is a usage pattern, no migration DDL needed — documented here

COMMENT ON TABLE courses IS
'Keyset pagination: WHERE (created_at, course_id) < ($1, $2)
 ORDER BY created_at DESC, course_id DESC LIMIT 20';

-- ═══════════════════════════════════════════════════
-- 5. Connection pool settings (in postgresql.conf)
-- ═══════════════════════════════════════════════════

-- These are recommendations for postgresql.conf / ALTER SYSTEM:
-- max_connections        = 100   (use PgBouncer for pooling)
-- shared_buffers         = 256MB
-- effective_cache_size   = 768MB
-- work_mem               = 4MB
-- maintenance_work_mem   = 64MB
-- random_page_cost       = 1.1  (SSD)
-- effective_io_concurrency = 200 (SSD)
-- wal_buffers            = 16MB
-- checkpoint_completion_target = 0.9

-- For Docker/prod: pass these via POSTGRES_INITDB_ARGS or postgresql.conf

-- ═══════════════════════════════════════════════════
-- 6. Slow query logging threshold
-- ═══════════════════════════════════════════════════
-- Server-wide settings do not belong in an application migration:
-- ALTER SYSTEM requires elevated privileges and writes postgresql.auto.conf.
-- Configure these in the DBA-managed postgresql.conf instead; see
-- docs/ops/postgresql.conf.example.
-- log_min_duration_statement = '100ms'
-- log_statement = 'none'

-- ═══════════════════════════════════════════════════
-- 7. Parallel query hints (PostgreSQL 14+)
-- ═══════════════════════════════════════════════════
ALTER TABLE courses       SET (parallel_workers = 2);
ALTER TABLE enrollments   SET (parallel_workers = 2);
ALTER TABLE lesson_progress SET (parallel_workers = 2);
ALTER TABLE attendance    SET (parallel_workers = 2);

-- ═══════════════════════════════════════════════════
-- 8. ANALYZE after new indexes
-- ═══════════════════════════════════════════════════
ANALYZE courses;
ANALYZE users;
ANALYZE lesson_progress;
ANALYZE attendance;
ANALYZE parent_student;
ANALYZE payment_receipts;
ANALYZE student_requests;
ANALYZE enrollments;
ANALYZE activity_log;

SELECT '017 query optimization complete' AS status;

-- ═══════════════════════════════════════════════════
-- 9. Drop الـ trigger المباشر لـ MV refresh
--    استبدله بـ Job Queue (src/Queue/Jobs/RefreshMaterializedViewsJob.php)
--    Cron: */5 * * * * php /var/www/ruya/cli/worker.php dispatch-mv-refresh
-- ═══════════════════════════════════════════════════
DROP TRIGGER IF EXISTS trg_refresh_mv_progress ON lesson_progress;

-- الـ function تبقى (يستدعيها الـ worker مباشرة)
