-- =====================================================
-- Phase 9: PostgreSQL Integrity Hardening
-- New constraints, checks, and index improvements
-- =====================================================

-- ── 1. Score logical constraint: score must not exceed max_score ───────────
-- PostgreSQL cannot reference other columns in column CHECK — use table constraint
ALTER TABLE grades
    DROP CONSTRAINT IF EXISTS chk_grade_score_range;
ALTER TABLE grades
    ADD  CONSTRAINT chk_grade_score_range
         CHECK (score <= max_score);

ALTER TABLE assignment_submissions
    DROP CONSTRAINT IF EXISTS chk_sub_score_range;
-- score nullable until graded — only check when not null
ALTER TABLE assignment_submissions
    ADD  CONSTRAINT chk_sub_score_valid
         CHECK (score IS NULL OR score >= 0);

-- ── 2. Enrollment: payment_amount non-negative ────────────────────────────
ALTER TABLE enrollments
    DROP CONSTRAINT IF EXISTS chk_enroll_amount;
ALTER TABLE enrollments
    ADD  CONSTRAINT chk_enroll_amount
         CHECK (payment_amount >= 0);

-- ── 3. quiz_attempts: time_taken non-negative ────────────────────────────
ALTER TABLE quiz_attempts
    DROP CONSTRAINT IF EXISTS chk_qa_time;
ALTER TABLE quiz_attempts
    ADD  CONSTRAINT chk_qa_time
         CHECK (time_taken_min IS NULL OR time_taken_min >= 0);

-- ── 4. lesson_progress: watch_seconds non-negative ──────────────────────
ALTER TABLE lesson_progress
    DROP CONSTRAINT IF EXISTS chk_lp_watch;
ALTER TABLE lesson_progress
    ADD  CONSTRAINT chk_lp_watch
         CHECK (watch_seconds >= 0 AND last_position >= 0);

-- ── 5. Missing FK indexes (FK columns without explicit index) ────────────
-- PostgreSQL does NOT auto-index FK columns — must add manually
CREATE INDEX IF NOT EXISTS idx_grades_course_id      ON grades       (course_id);
CREATE INDEX IF NOT EXISTS idx_grades_teacher_id     ON grades       (teacher_id);
CREATE INDEX IF NOT EXISTS idx_att_teacher_id        ON attendance   (teacher_id);
CREATE INDEX IF NOT EXISTS idx_att_course_date       ON attendance   (course_id, date);
CREATE INDEX IF NOT EXISTS idx_lessons_course_id     ON lessons      (course_id);
CREATE INDEX IF NOT EXISTS idx_subs_assignment_id    ON assignment_submissions (assignment_id);
CREATE INDEX IF NOT EXISTS idx_subs_student_id       ON assignment_submissions (student_id);
CREATE INDEX IF NOT EXISTS idx_qa_quiz_id            ON quiz_attempts (quiz_id);
CREATE INDEX IF NOT EXISTS idx_enroll_course_id      ON enrollments  (course_id);
CREATE INDEX IF NOT EXISTS idx_lp_lesson_id          ON lesson_progress (lesson_id);
CREATE INDEX IF NOT EXISTS idx_notif_user_unread     ON notifications (user_id) WHERE is_read = FALSE;
CREATE INDEX IF NOT EXISTS idx_ann_institution_id    ON announcements (institution_id);
CREATE INDEX IF NOT EXISTS idx_cert_student_course   ON certificates (student_id, course_id);
CREATE INDEX IF NOT EXISTS idx_parent_student_pid    ON parent_student (parent_id);

-- ── 6. Partial indexes for soft-delete queries ───────────────────────────
CREATE INDEX IF NOT EXISTS idx_users_active          ON users    (is_active) WHERE is_active = TRUE;
CREATE INDEX IF NOT EXISTS idx_courses_published     ON courses  (is_published, institution_id)
                                                      WHERE is_published = TRUE AND deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_lessons_active        ON lessons  (course_id, sort_order)
                                                      WHERE deleted_at IS NULL;

-- ── 7. Composite index for dashboard/report queries ──────────────────────
CREATE INDEX IF NOT EXISTS idx_grades_student_type   ON grades (student_id, grade_type, course_id);
CREATE INDEX IF NOT EXISTS idx_att_course_status     ON attendance (course_id, status, date);
CREATE INDEX IF NOT EXISTS idx_lp_student_lesson     ON lesson_progress (student_id, completed, lesson_id);

-- ── 8. cert_number uniqueness already on schema — verify NOT NULL ─────────
-- cert_number VARCHAR(100) UNIQUE — null allowed (before issuance), correct

-- ── 9. Prevent orphan lesson_progress if lesson deleted ──────────────────
-- lesson_progress.lesson_id FK already CASCADE — confirmed in schema ✅

-- ── 10. Report: grade letter computed column helper view ─────────────────
CREATE OR REPLACE VIEW v_grades_with_letter AS
SELECT
    g.*,
    CASE
        WHEN g.percentage >= 90 THEN 'A+'
        WHEN g.percentage >= 85 THEN 'A'
        WHEN g.percentage >= 80 THEN 'A-'
        WHEN g.percentage >= 75 THEN 'B+'
        WHEN g.percentage >= 70 THEN 'B'
        WHEN g.percentage >= 65 THEN 'C+'
        WHEN g.percentage >= 60 THEN 'C'
        WHEN g.percentage >= 50 THEN 'D'
        ELSE 'F'
    END AS computed_letter
FROM (
    SELECT *, ROUND((score / NULLIF(max_score,0)) * 100, 2) AS percentage
    FROM grades
) g;

-- ── 11. Concurrency safety: Advisory lock helper comment ─────────────────
-- For enrollment race condition, use PostgreSQL advisory locks in PHP:
-- SELECT pg_try_advisory_xact_lock(student_id::bigint, course_id::bigint)
-- before INSERT INTO enrollments — see StudentController.php

SELECT 'Phase 9 integrity hardening complete' AS status;
