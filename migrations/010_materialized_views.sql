-- =====================================================
-- Phase 10: Materialized Views for Heavy Reports
-- PostgreSQL-native performance optimization
-- =====================================================

-- ── 1. Student progress summary ──────────────────────────────────────────────
-- يُستخدم في: student_page, parent_page, admin reports
CREATE MATERIALIZED VIEW IF NOT EXISTS mv_student_progress AS
SELECT
    e.student_id,
    e.course_id,
    c.title                                                     AS course_title,
    c.cached_lesson_count                                       AS total_lessons,
    COALESCE(prog.done_lessons, 0)                             AS done_lessons,
    CASE
        WHEN c.cached_lesson_count > 0
        THEN ROUND(COALESCE(prog.done_lessons,0)::numeric
                   / c.cached_lesson_count * 100, 1)
        ELSE 0
    END                                                         AS progress_pct,
    e.enrolled_at,
    e.certificate_issued
FROM enrollments e
JOIN courses c ON e.course_id = c.course_id
LEFT JOIN (
    SELECT l.course_id, lp.student_id, COUNT(*) AS done_lessons
    FROM lesson_progress lp
    JOIN lessons l ON lp.lesson_id = l.lesson_id
    WHERE lp.completed = TRUE
    GROUP BY l.course_id, lp.student_id
) prog ON prog.course_id = e.course_id AND prog.student_id = e.student_id;

CREATE UNIQUE INDEX IF NOT EXISTS mv_sp_student_course
    ON mv_student_progress (student_id, course_id);
CREATE INDEX IF NOT EXISTS mv_sp_course ON mv_student_progress (course_id);

-- ── 2. Institution dashboard stats ───────────────────────────────────────────
-- يُستخدم في: institution_page, admin_page
CREATE MATERIALIZED VIEW IF NOT EXISTS mv_institution_stats AS
SELECT
    i.institution_id,
    i.name                                                      AS institution_name,
    COUNT(DISTINCT iu.user_id) FILTER (WHERE iu.role_in_inst = 'student')  AS student_count,
    COUNT(DISTINCT iu.user_id) FILTER (WHERE iu.role_in_inst = 'teacher')  AS teacher_count,
    COUNT(DISTINCT iu.user_id) FILTER (WHERE iu.role_in_inst = 'parent')   AS parent_count,
    COUNT(DISTINCT c.course_id) FILTER (WHERE c.is_published = TRUE)        AS published_courses,
    COUNT(DISTINCT c.course_id)                                              AS total_courses,
    COUNT(DISTINCT e.enrollment_id)                                          AS total_enrollments,
    COALESCE(pr.pending_receipts, 0)                                        AS pending_receipts,
    COALESCE(sr.pending_requests, 0)                                        AS pending_requests
FROM institutions i
LEFT JOIN institution_users iu ON iu.institution_id = i.institution_id
LEFT JOIN courses c ON c.institution_id = i.institution_id AND c.deleted_at IS NULL
LEFT JOIN enrollments e ON e.course_id = c.course_id
LEFT JOIN (
    SELECT institution_id, COUNT(*) AS pending_receipts
    FROM payment_receipts WHERE status = 'pending'
    GROUP BY institution_id
) pr ON pr.institution_id = i.institution_id
LEFT JOIN (
    SELECT institution_id, COUNT(*) AS pending_requests
    FROM student_requests WHERE status = 'pending'
    GROUP BY institution_id
) sr ON sr.institution_id = i.institution_id
GROUP BY i.institution_id, i.name, pr.pending_receipts, sr.pending_requests;

CREATE UNIQUE INDEX IF NOT EXISTS mv_is_inst ON mv_institution_stats (institution_id);

-- ── 3. Attendance summary per student per course ──────────────────────────────
-- يُستخدم في: parent_page, teacher_page, student_page
CREATE MATERIALIZED VIEW IF NOT EXISTS mv_attendance_summary AS
SELECT
    student_id,
    course_id,
    COUNT(*) FILTER (WHERE status = 'present')  AS present_count,
    COUNT(*) FILTER (WHERE status = 'absent')   AS absent_count,
    COUNT(*) FILTER (WHERE status = 'late')     AS late_count,
    COUNT(*) FILTER (WHERE status = 'excused')  AS excused_count,
    COUNT(*)                                     AS total_sessions,
    MAX(date)                                    AS last_session_date,
    ROUND(
        COUNT(*) FILTER (WHERE status IN ('present','late'))::numeric
        / NULLIF(COUNT(*), 0) * 100, 1
    )                                            AS attendance_pct
FROM attendance
GROUP BY student_id, course_id;

CREATE UNIQUE INDEX IF NOT EXISTS mv_att_student_course
    ON mv_attendance_summary (student_id, course_id);
CREATE INDEX IF NOT EXISTS mv_att_course ON mv_attendance_summary (course_id);

-- ── 4. Quiz performance report ────────────────────────────────────────────────
-- يُستخدم في: ExamModel::buildReport(), admin
CREATE MATERIALIZED VIEW IF NOT EXISTS mv_quiz_performance AS
SELECT
    qa.quiz_id,
    COUNT(*)                                          AS total_attempts,
    COUNT(DISTINCT qa.student_id)                     AS unique_students,
    ROUND(AVG(qa.percentage), 2)                      AS avg_score,
    ROUND(AVG(qa.time_taken_min), 1)                  AS avg_time_min,
    COUNT(*) FILTER (WHERE qa.passed = TRUE)          AS pass_count,
    ROUND(
        COUNT(*) FILTER (WHERE qa.passed = TRUE)::numeric
        / NULLIF(COUNT(*), 0) * 100, 1
    )                                                  AS pass_rate,
    MIN(qa.percentage)                                 AS min_score,
    MAX(qa.percentage)                                 AS max_score,
    MAX(qa.attempted_at)                               AS last_attempt_at
FROM quiz_attempts qa
GROUP BY qa.quiz_id;

CREATE UNIQUE INDEX IF NOT EXISTS mv_qp_quiz ON mv_quiz_performance (quiz_id);

-- ── 5. Refresh function — call from cron or after bulk writes ─────────────────
CREATE OR REPLACE FUNCTION fn_refresh_all_views()
RETURNS void LANGUAGE plpgsql AS $$
BEGIN
    REFRESH MATERIALIZED VIEW CONCURRENTLY mv_student_progress;
    REFRESH MATERIALIZED VIEW CONCURRENTLY mv_institution_stats;
    REFRESH MATERIALIZED VIEW CONCURRENTLY mv_attendance_summary;
    REFRESH MATERIALIZED VIEW CONCURRENTLY mv_quiz_performance;
END;
$$;

-- ── 6. Time-gated MV refresh — لا يُشغَّل أكثر من مرة كل 60 ثانية ──────────
-- الإصلاح: الـ trigger القديم كان يُشغّل REFRESH بعد كل INSERT مما يُبطئ
-- الكتابة تحت الحمولة العالية. الحل: جدول meta يتتبع آخر refresh.

CREATE TABLE IF NOT EXISTS mv_refresh_meta (
    view_name  TEXT PRIMARY KEY,
    last_refresh TIMESTAMPTZ NOT NULL DEFAULT '1970-01-01'
);

INSERT INTO mv_refresh_meta (view_name) VALUES ('mv_student_progress')
    ON CONFLICT DO NOTHING;

CREATE OR REPLACE FUNCTION fn_refresh_student_progress()
RETURNS TRIGGER LANGUAGE plpgsql AS $$
DECLARE
    v_last TIMESTAMPTZ;
BEGIN
    -- تحقق من آخر وقت refresh — إذا مضى أقل من 60 ثانية، تجاهل
    SELECT last_refresh INTO v_last
    FROM mv_refresh_meta
    WHERE view_name = 'mv_student_progress'
    FOR UPDATE SKIP LOCKED;  -- تجنب deadlock تحت concurrency

    IF v_last IS NULL OR (NOW() - v_last) > INTERVAL '60 seconds' THEN
        REFRESH MATERIALIZED VIEW CONCURRENTLY mv_student_progress;
        UPDATE mv_refresh_meta
        SET last_refresh = NOW()
        WHERE view_name = 'mv_student_progress';
    END IF;

    RETURN NULL;
END;
$$;

DROP TRIGGER IF EXISTS trg_refresh_mv_progress ON lesson_progress;
CREATE TRIGGER trg_refresh_mv_progress
    AFTER INSERT OR UPDATE ON lesson_progress
    FOR EACH STATEMENT
    EXECUTE FUNCTION fn_refresh_student_progress();

-- Cron بديل أكثر أماناً (يُوصى به في production بدلاً من الـ trigger):
-- * * * * * psql -d ruya -c "SELECT fn_refresh_all_views();" >/dev/null 2>&1
-- لتعطيل الـ trigger واستخدام cron فقط:
-- DROP TRIGGER IF EXISTS trg_refresh_mv_progress ON lesson_progress;

SELECT 'Phase 10 materialized views created' AS status;
