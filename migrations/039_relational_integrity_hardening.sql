-- =====================================================
-- 039_relational_integrity_hardening.sql
-- Forward-only relational integrity, exam isolation, and
-- tenant-safe reporting for the Ruya multi-institution platform.
--
-- Run only as ruya_migrate. Constraints are initially NOT VALID
-- so legacy inconsistencies are not silently deleted or assigned.
-- PostgreSQL enforces them for new/changed rows immediately.
-- =====================================================

DO $$
BEGIN
    IF current_user <> 'ruya_migrate' THEN
        RAISE EXCEPTION 'Migration 039 must run as ruya_migrate';
    END IF;
END;
$$;

SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '5min';

-- -----------------------------------------------------
-- 1. Candidate keys for composite foreign keys.
-- These prevent child records from combining IDs belonging
-- to different courses, quizzes, attempts, or institutions.
-- -----------------------------------------------------
CREATE UNIQUE INDEX IF NOT EXISTS uq_courses_course_institution
    ON public.courses (course_id, institution_id);
CREATE UNIQUE INDEX IF NOT EXISTS uq_sections_section_course
    ON public.course_sections (section_id, course_id);
CREATE UNIQUE INDEX IF NOT EXISTS uq_lessons_lesson_course
    ON public.lessons (lesson_id, course_id);
CREATE UNIQUE INDEX IF NOT EXISTS uq_quizzes_quiz_course
    ON public.quizzes (quiz_id, course_id);
CREATE UNIQUE INDEX IF NOT EXISTS uq_questions_question_quiz
    ON public.quiz_questions (question_id, quiz_id);
CREATE UNIQUE INDEX IF NOT EXISTS uq_attempts_attempt_quiz
    ON public.quiz_attempts (attempt_id, quiz_id);
CREATE UNIQUE INDEX IF NOT EXISTS uq_membership_user_institution
    ON public.institution_users (user_id, institution_id);

-- -----------------------------------------------------
-- 2. Enforce same-course relationships.
-- A lesson cannot point to a section from another course;
-- a quiz/assignment cannot point to a lesson from another
-- course; a quiz cannot claim a different institution.
-- -----------------------------------------------------
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.lessons'::regclass AND conname='fk_lessons_section_same_course') THEN
        ALTER TABLE public.lessons
            ADD CONSTRAINT fk_lessons_section_same_course
            FOREIGN KEY (section_id, course_id)
            REFERENCES public.course_sections (section_id, course_id)
            ON DELETE SET NULL (section_id)
            NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.quizzes'::regclass AND conname='fk_quizzes_lesson_same_course') THEN
        ALTER TABLE public.quizzes
            ADD CONSTRAINT fk_quizzes_lesson_same_course
            FOREIGN KEY (lesson_id, course_id)
            REFERENCES public.lessons (lesson_id, course_id)
            ON DELETE SET NULL (lesson_id)
            NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.assignments'::regclass AND conname='fk_assignments_lesson_same_course') THEN
        ALTER TABLE public.assignments DROP CONSTRAINT IF EXISTS fk_assign_lesson;
        ALTER TABLE public.assignments
            ADD CONSTRAINT fk_assignments_lesson_same_course
            FOREIGN KEY (lesson_id, course_id)
            REFERENCES public.lessons (lesson_id, course_id)
            ON DELETE SET NULL (lesson_id)
            NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.quizzes'::regclass AND conname='fk_quizzes_course_institution') THEN
        ALTER TABLE public.quizzes
            ADD CONSTRAINT fk_quizzes_course_institution
            FOREIGN KEY (course_id, institution_id)
            REFERENCES public.courses (course_id, institution_id)
            ON DELETE CASCADE
            NOT VALID;
    END IF;
END;
$$;

-- -----------------------------------------------------
-- 3. Exam answer integrity and tenant row security.
-- quiz_id is derived from the attempt by a trigger, so the
-- application cannot pair an attempt with another quiz's
-- question even if it omits or forges quiz_id.
-- -----------------------------------------------------
ALTER TABLE public.quiz_answer_details
    ADD COLUMN IF NOT EXISTS quiz_id INT;

UPDATE public.quiz_answer_details qad
   SET quiz_id = qa.quiz_id
  FROM public.quiz_attempts qa
 WHERE qa.attempt_id = qad.attempt_id
   AND qad.quiz_id IS NULL;

ALTER TABLE public.quiz_answer_details
    ALTER COLUMN quiz_id SET NOT NULL;

CREATE OR REPLACE FUNCTION public.ruya_set_answer_detail_quiz()
RETURNS TRIGGER
LANGUAGE plpgsql
SET search_path = pg_catalog, public, pg_temp
AS $$
DECLARE
    v_quiz_id INTEGER;
BEGIN
    SELECT qa.quiz_id
      INTO v_quiz_id
      FROM public.quiz_attempts qa
     WHERE qa.attempt_id = NEW.attempt_id;

    IF v_quiz_id IS NULL THEN
        RAISE EXCEPTION 'Quiz attempt does not exist or is not visible'
            USING ERRCODE = '23503';
    END IF;

    IF NEW.quiz_id IS NOT NULL AND NEW.quiz_id <> v_quiz_id THEN
        RAISE EXCEPTION 'Answer detail quiz must match its attempt'
            USING ERRCODE = '23514';
    END IF;

    NEW.quiz_id := v_quiz_id;
    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_ruya_answer_detail_quiz ON public.quiz_answer_details;
CREATE TRIGGER trg_ruya_answer_detail_quiz
    BEFORE INSERT OR UPDATE OF attempt_id, question_id, quiz_id
    ON public.quiz_answer_details
    FOR EACH ROW
    EXECUTE FUNCTION public.ruya_set_answer_detail_quiz();

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.quiz_answer_details'::regclass AND conname='fk_answer_detail_attempt_quiz') THEN
        ALTER TABLE public.quiz_answer_details
            ADD CONSTRAINT fk_answer_detail_attempt_quiz
            FOREIGN KEY (attempt_id, quiz_id)
            REFERENCES public.quiz_attempts (attempt_id, quiz_id)
            ON DELETE CASCADE
            NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.quiz_answer_details'::regclass AND conname='fk_answer_detail_question_quiz') THEN
        ALTER TABLE public.quiz_answer_details
            ADD CONSTRAINT fk_answer_detail_question_quiz
            FOREIGN KEY (question_id, quiz_id)
            REFERENCES public.quiz_questions (question_id, quiz_id)
            ON DELETE CASCADE
            NOT VALID;
    END IF;
END;
$$;

CREATE INDEX IF NOT EXISTS idx_answer_details_attempt_quiz
    ON public.quiz_answer_details (attempt_id, quiz_id);
CREATE INDEX IF NOT EXISTS idx_answer_details_question_quiz
    ON public.quiz_answer_details (question_id, quiz_id);

ALTER TABLE public.quiz_answer_details ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.quiz_answer_details FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS ruya_quiz_answer_detail_tenant ON public.quiz_answer_details;
CREATE POLICY ruya_quiz_answer_detail_tenant
    ON public.quiz_answer_details
    FOR ALL TO ruya_app
    USING (
        public.ruya_rls_bypass()
        OR EXISTS (
            SELECT 1
              FROM public.quiz_attempts qa
              JOIN public.quizzes q ON q.quiz_id = qa.quiz_id
              JOIN public.courses c ON c.course_id = q.course_id
             WHERE qa.attempt_id = quiz_answer_details.attempt_id
               AND qa.quiz_id = quiz_answer_details.quiz_id
               AND c.institution_id = public.ruya_rls_tenant_id()
        )
    )
    WITH CHECK (
        public.ruya_rls_bypass()
        OR EXISTS (
            SELECT 1
              FROM public.quiz_attempts qa
              JOIN public.quizzes q ON q.quiz_id = qa.quiz_id
              JOIN public.courses c ON c.course_id = q.course_id
             WHERE qa.attempt_id = quiz_answer_details.attempt_id
               AND qa.quiz_id = quiz_answer_details.quiz_id
               AND c.institution_id = public.ruya_rls_tenant_id()
        )
    );

-- Quiz reports are tenant business data, not global reports.
ALTER TABLE public.quiz_reports ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.quiz_reports FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS ruya_quiz_report_tenant ON public.quiz_reports;
CREATE POLICY ruya_quiz_report_tenant
    ON public.quiz_reports
    FOR ALL TO ruya_app
    USING (
        public.ruya_rls_bypass()
        OR EXISTS (
            SELECT 1
              FROM public.quizzes q
              JOIN public.courses c ON c.course_id = q.course_id
             WHERE q.quiz_id = quiz_reports.quiz_id
               AND c.institution_id = public.ruya_rls_tenant_id()
        )
    )
    WITH CHECK (
        public.ruya_rls_bypass()
        OR EXISTS (
            SELECT 1
              FROM public.quizzes q
              JOIN public.courses c ON c.course_id = q.course_id
             WHERE q.quiz_id = quiz_reports.quiz_id
               AND c.institution_id = public.ruya_rls_tenant_id()
        )
    );

-- -----------------------------------------------------
-- 4. Require business records to reference a real member
-- of the same institution. NOT VALID preserves legacy rows
-- for reporting/reconciliation but enforces future writes.
-- -----------------------------------------------------
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.enrollments'::regclass AND conname='fk_enrollments_student_membership') THEN
        ALTER TABLE public.enrollments
            ADD CONSTRAINT fk_enrollments_student_membership
            FOREIGN KEY (student_id, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.grades'::regclass AND conname='fk_grades_student_membership') THEN
        ALTER TABLE public.grades
            ADD CONSTRAINT fk_grades_student_membership
            FOREIGN KEY (student_id, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.payment_receipts'::regclass AND conname='fk_receipts_student_membership') THEN
        ALTER TABLE public.payment_receipts
            ADD CONSTRAINT fk_receipts_student_membership
            FOREIGN KEY (student_id, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.student_requests'::regclass AND conname='fk_requests_student_membership') THEN
        ALTER TABLE public.student_requests
            ADD CONSTRAINT fk_requests_student_membership
            FOREIGN KEY (student_id, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.teacher_notes'::regclass AND conname='fk_teacher_notes_teacher_membership') THEN
        ALTER TABLE public.teacher_notes
            ADD CONSTRAINT fk_teacher_notes_teacher_membership
            FOREIGN KEY (teacher_id, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.teacher_notes'::regclass AND conname='fk_teacher_notes_student_membership') THEN
        ALTER TABLE public.teacher_notes
            ADD CONSTRAINT fk_teacher_notes_student_membership
            FOREIGN KEY (student_id, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;
END;
$$;

CREATE INDEX IF NOT EXISTS idx_enrollments_student_institution
    ON public.enrollments (student_id, institution_id);
CREATE INDEX IF NOT EXISTS idx_grades_student_institution
    ON public.grades (student_id, institution_id);
CREATE INDEX IF NOT EXISTS idx_receipts_student_institution
    ON public.payment_receipts (student_id, institution_id);
CREATE INDEX IF NOT EXISTS idx_requests_student_institution
    ON public.student_requests (student_id, institution_id);
CREATE INDEX IF NOT EXISTS idx_teacher_notes_student_institution
    ON public.teacher_notes (student_id, institution_id);

-- Enrollment ownership must match the course's actual visibility.
-- Public institution-neutral courses may be enrolled by a tenant member,
-- but a private course can never be enrolled under a different institution.
CREATE OR REPLACE FUNCTION public.ruya_validate_enrollment_course_tenant()
RETURNS TRIGGER
LANGUAGE plpgsql
SET search_path = pg_catalog, public, pg_temp
AS $$
DECLARE
    v_course_institution INTEGER;
    v_access_type TEXT;
BEGIN
    SELECT c.institution_id, c.access_type
      INTO v_course_institution, v_access_type
      FROM public.courses c
     WHERE c.course_id = NEW.course_id;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Enrollment course does not exist'
            USING ERRCODE = '23503';
    END IF;

    IF v_course_institution IS NULL THEN
        IF COALESCE(v_access_type, '') <> 'public' THEN
            RAISE EXCEPTION 'Only public institution-neutral courses may be enrolled without a course institution'
                USING ERRCODE = '23514';
        END IF;
    ELSIF NEW.institution_id IS DISTINCT FROM v_course_institution THEN
        RAISE EXCEPTION 'Enrollment institution must match the course institution'
            USING ERRCODE = '23514';
    END IF;

    IF NEW.institution_id IS NULL THEN
        RAISE EXCEPTION 'Enrollment must be attributed to a student institution'
            USING ERRCODE = '23514';
    END IF;

    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_ruya_enrollment_course_tenant ON public.enrollments;
CREATE TRIGGER trg_ruya_enrollment_course_tenant
    BEFORE INSERT OR UPDATE OF course_id, institution_id
    ON public.enrollments
    FOR EACH ROW
    EXECUTE FUNCTION public.ruya_validate_enrollment_course_tenant();

-- -----------------------------------------------------
-- 5. Prevent institution deletion from globalizing courses.
-- The previous ON DELETE SET NULL behavior could turn a
-- tenant course into a NULL-institution public catalogue row.
-- Institution removal must be an explicit data migration.
-- -----------------------------------------------------
DO $$
DECLARE
    v_attnum SMALLINT;
    v_constraint RECORD;
BEGIN
    SELECT attnum INTO v_attnum
      FROM pg_attribute
     WHERE attrelid = 'public.courses'::regclass
       AND attname = 'institution_id'
       AND NOT attisdropped;

    FOR v_constraint IN
        SELECT conname
          FROM pg_constraint
         WHERE conrelid = 'public.courses'::regclass
           AND confrelid = 'public.institutions'::regclass
           AND contype = 'f'
           AND conkey = ARRAY[v_attnum]::SMALLINT[]
    LOOP
        EXECUTE format('ALTER TABLE public.courses DROP CONSTRAINT %I', v_constraint.conname);
    END LOOP;

    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
         WHERE conrelid = 'public.courses'::regclass
           AND conname = 'fk_courses_institution_restrict'
    ) THEN
        ALTER TABLE public.courses
            ADD CONSTRAINT fk_courses_institution_restrict
            FOREIGN KEY (institution_id)
            REFERENCES public.institutions (institution_id)
            ON DELETE RESTRICT
            NOT VALID;
    END IF;
END;
$$;

-- -----------------------------------------------------
-- 6. Parent/student links must represent a genuine
-- parent-to-student relationship in the same institution.
-- -----------------------------------------------------
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.parent_student'::regclass AND conname='chk_parent_student_distinct_users') THEN
        ALTER TABLE public.parent_student
            ADD CONSTRAINT chk_parent_student_distinct_users
            CHECK (parent_id <> student_id)
            NOT VALID;
    END IF;
END;
$$;

DROP POLICY IF EXISTS ruya_parent_student_tenant ON public.parent_student;
CREATE POLICY ruya_parent_student_tenant
    ON public.parent_student
    FOR ALL TO ruya_app
    USING (
        public.ruya_rls_bypass()
        OR EXISTS (
            SELECT 1
              FROM public.institution_users p
              JOIN public.institution_users s
                ON s.institution_id = p.institution_id
             WHERE p.user_id = parent_student.parent_id
               AND p.role_in_inst = 'parent'
               AND s.user_id = parent_student.student_id
               AND s.role_in_inst = 'student'
               AND p.institution_id = public.ruya_rls_tenant_id()
        )
    )
    WITH CHECK (
        public.ruya_rls_bypass()
        OR EXISTS (
            SELECT 1
              FROM public.institution_users p
              JOIN public.institution_users s
                ON s.institution_id = p.institution_id
             WHERE p.user_id = parent_student.parent_id
               AND p.role_in_inst = 'parent'
               AND s.user_id = parent_student.student_id
               AND s.role_in_inst = 'student'
               AND p.institution_id = public.ruya_rls_tenant_id()
        )
    );

-- -----------------------------------------------------
-- 7. Domain checks. NOT VALID avoids blocking migration
-- on historical rows; they are enforced for new changes.
-- -----------------------------------------------------
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.quiz_answer_details'::regclass AND conname='chk_answer_detail_nonnegative') THEN
        ALTER TABLE public.quiz_answer_details
            ADD CONSTRAINT chk_answer_detail_nonnegative
            CHECK (points_earned >= 0 AND time_spent_sec >= 0)
            NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.quizzes'::regclass AND conname='chk_quiz_time_and_attempts') THEN
        ALTER TABLE public.quizzes
            ADD CONSTRAINT chk_quiz_time_and_attempts
            CHECK (time_limit_min >= 0 AND pass_score BETWEEN 0 AND 100 AND max_attempts >= 1)
            NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.quizzes'::regclass AND conname='chk_quiz_availability_window') THEN
        ALTER TABLE public.quizzes
            ADD CONSTRAINT chk_quiz_availability_window
            CHECK (available_from IS NULL OR available_until IS NULL OR available_until >= available_from)
            NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.assignments'::regclass AND conname='chk_assignment_score_range') THEN
        ALTER TABLE public.assignments
            ADD CONSTRAINT chk_assignment_score_range
            CHECK (max_score > 0 AND pass_score >= 0 AND pass_score <= max_score)
            NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.quiz_reports'::regclass AND conname='chk_quiz_report_metrics') THEN
        ALTER TABLE public.quiz_reports
            ADD CONSTRAINT chk_quiz_report_metrics
            CHECK (
                total_attempts >= 0
                AND (avg_score IS NULL OR avg_score BETWEEN 0 AND 100)
                AND (pass_rate IS NULL OR pass_rate BETWEEN 0 AND 100)
            )
            NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.payment_receipts'::regclass AND conname='chk_receipt_amount_nonnegative') THEN
        ALTER TABLE public.payment_receipts
            ADD CONSTRAINT chk_receipt_amount_nonnegative
            CHECK (amount IS NULL OR amount >= 0)
            NOT VALID;
    END IF;
END;
$$;

-- -----------------------------------------------------
-- 8. Protect reporting data. Materialized views cannot
-- carry row-level security policies. Keep their physical
-- cache private, expose same-shape security-barrier views
-- that filter rows using the active transaction context.
--
-- Also fix the old refresh trigger: it attempted REFRESH
-- MATERIALIZED VIEW CONCURRENTLY from a trigger/transaction,
-- which PostgreSQL rejects and could break lesson progress writes.
-- -----------------------------------------------------
CREATE OR REPLACE FUNCTION public.ruya_session_bypass()
RETURNS BOOLEAN
LANGUAGE SQL
STABLE
PARALLEL SAFE
AS $$
    SELECT COALESCE(current_setting('ruya.tenant_bypass', true), 'off') = 'on'
$$;

REVOKE ALL ON FUNCTION public.ruya_session_bypass() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION public.ruya_session_bypass() TO ruya_app, ruya_readonly, ruya_migrate;

DROP TRIGGER IF EXISTS trg_refresh_mv_progress ON public.lesson_progress;
DROP FUNCTION IF EXISTS public.fn_refresh_student_progress();

ALTER MATERIALIZED VIEW public.mv_student_progress RENAME TO mv_student_progress_cache;
ALTER MATERIALIZED VIEW public.mv_institution_stats RENAME TO mv_institution_stats_cache;
ALTER MATERIALIZED VIEW public.mv_attendance_summary RENAME TO mv_attendance_summary_cache;
ALTER MATERIALIZED VIEW public.mv_quiz_performance RENAME TO mv_quiz_performance_cache;

ALTER MATERIALIZED VIEW public.mv_student_progress_cache OWNER TO ruya_migrate;
ALTER MATERIALIZED VIEW public.mv_institution_stats_cache OWNER TO ruya_migrate;
ALTER MATERIALIZED VIEW public.mv_attendance_summary_cache OWNER TO ruya_migrate;
ALTER MATERIALIZED VIEW public.mv_quiz_performance_cache OWNER TO ruya_migrate;

REVOKE ALL ON TABLE
    public.mv_student_progress_cache,
    public.mv_institution_stats_cache,
    public.mv_attendance_summary_cache,
    public.mv_quiz_performance_cache
FROM PUBLIC, ruya_app, ruya_readonly;

REVOKE ALL ON TABLE public.mv_refresh_meta FROM PUBLIC, ruya_app, ruya_readonly;

CREATE OR REPLACE VIEW public.mv_student_progress
WITH (security_barrier = true)
AS
SELECT cache.*
  FROM public.mv_student_progress_cache cache
  JOIN public.courses c ON c.course_id = cache.course_id
  JOIN public.institution_users iu ON iu.user_id = cache.student_id
 WHERE public.ruya_session_bypass()
    OR (
        iu.institution_id = public.ruya_rls_tenant_id()
        AND (
            c.institution_id = public.ruya_rls_tenant_id()
            OR (c.institution_id IS NULL AND c.access_type = 'public')
        )
    );

CREATE OR REPLACE VIEW public.mv_institution_stats
WITH (security_barrier = true)
AS
SELECT cache.*
  FROM public.mv_institution_stats_cache cache
 WHERE public.ruya_session_bypass()
    OR cache.institution_id = public.ruya_rls_tenant_id();

CREATE OR REPLACE VIEW public.mv_attendance_summary
WITH (security_barrier = true)
AS
SELECT cache.*
  FROM public.mv_attendance_summary_cache cache
  JOIN public.courses c ON c.course_id = cache.course_id
  JOIN public.institution_users iu ON iu.user_id = cache.student_id
 WHERE public.ruya_session_bypass()
    OR (
        iu.institution_id = public.ruya_rls_tenant_id()
        AND (
            c.institution_id = public.ruya_rls_tenant_id()
            OR (c.institution_id IS NULL AND c.access_type = 'public')
        )
    );

CREATE OR REPLACE VIEW public.mv_quiz_performance
WITH (security_barrier = true)
AS
SELECT cache.*
  FROM public.mv_quiz_performance_cache cache
  JOIN public.quizzes q ON q.quiz_id = cache.quiz_id
  JOIN public.courses c ON c.course_id = q.course_id
 WHERE public.ruya_session_bypass()
    OR c.institution_id = public.ruya_rls_tenant_id();

REVOKE ALL ON TABLE
    public.mv_student_progress,
    public.mv_institution_stats,
    public.mv_attendance_summary,
    public.mv_quiz_performance
FROM PUBLIC, ruya_app, ruya_readonly;
GRANT SELECT ON TABLE
    public.mv_student_progress,
    public.mv_institution_stats,
    public.mv_attendance_summary,
    public.mv_quiz_performance
TO ruya_app, ruya_readonly;

-- Only a controlled SECURITY DEFINER entry point can refresh global caches.
-- Non-concurrent refresh works inside the short transaction created by
-- Database::query(); the previous job attempted CONCURRENTLY in that
-- transaction and was not operationally valid.
CREATE OR REPLACE FUNCTION public.fn_refresh_all_views()
RETURNS VOID
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public, pg_temp
AS $$
BEGIN
    REFRESH MATERIALIZED VIEW public.mv_student_progress_cache;
    REFRESH MATERIALIZED VIEW public.mv_institution_stats_cache;
    REFRESH MATERIALIZED VIEW public.mv_attendance_summary_cache;
    REFRESH MATERIALIZED VIEW public.mv_quiz_performance_cache;

    INSERT INTO public.mv_refresh_meta (view_name, last_refresh)
    VALUES
        ('mv_student_progress', NOW()),
        ('mv_institution_stats', NOW()),
        ('mv_attendance_summary', NOW()),
        ('mv_quiz_performance', NOW())
    ON CONFLICT (view_name)
    DO UPDATE SET last_refresh = EXCLUDED.last_refresh;
END;
$$;

REVOKE ALL ON FUNCTION public.fn_refresh_all_views() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION public.fn_refresh_all_views() TO ruya_app;

COMMENT ON VIEW public.mv_student_progress IS
    'Tenant-filtered security-barrier view over private global refresh cache; query this view, never the cache table.';
COMMENT ON VIEW public.mv_institution_stats IS
    'Tenant-filtered security-barrier view over private global refresh cache; query this view, never the cache table.';
COMMENT ON VIEW public.mv_attendance_summary IS
    'Tenant-filtered security-barrier view over private global refresh cache; query this view, never the cache table.';
COMMENT ON VIEW public.mv_quiz_performance IS
    'Tenant-filtered security-barrier view over private global refresh cache; query this view, never the cache table.';

-- Regular views created before RLS must use caller privileges so the
-- underlying users/grades RLS policies apply to the requesting role.
ALTER VIEW public.v_students SET (security_invoker = true);
ALTER VIEW public.v_teachers SET (security_invoker = true);
ALTER VIEW public.v_grades_with_letter SET (security_invoker = true);

-- -----------------------------------------------------
-- 9. Audit helpers for legacy rows before constraints can
-- be validated. This view exposes only issue counts.
-- -----------------------------------------------------
CREATE OR REPLACE VIEW public.v_ruya_integrity_findings
WITH (security_barrier = true)
AS
SELECT 'lesson_section_course_mismatch'::TEXT AS issue_key, COUNT(*)::BIGINT AS row_count
  FROM public.lessons l
  JOIN public.course_sections s ON s.section_id = l.section_id
 WHERE s.course_id <> l.course_id
UNION ALL
SELECT 'quiz_lesson_course_mismatch', COUNT(*)::BIGINT
  FROM public.quizzes q
  JOIN public.lessons l ON l.lesson_id = q.lesson_id
 WHERE l.course_id <> q.course_id
UNION ALL
SELECT 'assignment_lesson_course_mismatch', COUNT(*)::BIGINT
  FROM public.assignments a
  JOIN public.lessons l ON l.lesson_id = a.lesson_id
 WHERE l.course_id <> a.course_id
UNION ALL
SELECT 'quiz_course_institution_mismatch', COUNT(*)::BIGINT
  FROM public.quizzes q
  JOIN public.courses c ON c.course_id = q.course_id
 WHERE q.institution_id IS DISTINCT FROM c.institution_id
UNION ALL
SELECT 'answer_question_quiz_mismatch', COUNT(*)::BIGINT
  FROM public.quiz_answer_details d
  JOIN public.quiz_questions q ON q.question_id = d.question_id
 WHERE q.quiz_id <> d.quiz_id
UNION ALL
SELECT 'enrollment_student_membership_missing', COUNT(*)::BIGINT
  FROM public.enrollments e
  LEFT JOIN public.institution_users iu
    ON iu.user_id = e.student_id AND iu.institution_id = e.institution_id
 WHERE e.institution_id IS NOT NULL AND iu.user_id IS NULL
UNION ALL
SELECT 'grade_student_membership_missing', COUNT(*)::BIGINT
  FROM public.grades g
  LEFT JOIN public.institution_users iu
    ON iu.user_id = g.student_id AND iu.institution_id = g.institution_id
 WHERE g.institution_id IS NOT NULL AND iu.user_id IS NULL
UNION ALL
SELECT 'receipt_student_membership_missing', COUNT(*)::BIGINT
  FROM public.payment_receipts p
  LEFT JOIN public.institution_users iu
    ON iu.user_id = p.student_id AND iu.institution_id = p.institution_id
 WHERE p.institution_id IS NOT NULL AND iu.user_id IS NULL
UNION ALL
SELECT 'request_student_membership_missing', COUNT(*)::BIGINT
  FROM public.student_requests r
  LEFT JOIN public.institution_users iu
    ON iu.user_id = r.student_id AND iu.institution_id = r.institution_id
 WHERE r.institution_id IS NOT NULL AND iu.user_id IS NULL
UNION ALL
SELECT 'teacher_note_teacher_membership_missing', COUNT(*)::BIGINT
  FROM public.teacher_notes n
  LEFT JOIN public.institution_users iu
    ON iu.user_id = n.teacher_id AND iu.institution_id = n.institution_id
 WHERE n.institution_id IS NOT NULL AND iu.user_id IS NULL
UNION ALL
SELECT 'teacher_note_student_membership_missing', COUNT(*)::BIGINT
  FROM public.teacher_notes n
  LEFT JOIN public.institution_users iu
    ON iu.user_id = n.student_id AND iu.institution_id = n.institution_id
 WHERE n.institution_id IS NOT NULL AND iu.user_id IS NULL
UNION ALL
SELECT 'self_parent_student_link', COUNT(*)::BIGINT
  FROM public.parent_student p
 WHERE p.parent_id = p.student_id;

REVOKE ALL ON TABLE public.v_ruya_integrity_findings FROM PUBLIC, ruya_app, ruya_readonly;
GRANT SELECT ON TABLE public.v_ruya_integrity_findings TO ruya_migrate;

COMMENT ON VIEW public.v_ruya_integrity_findings IS
    'Count-only report of legacy rows that must be reconciled before VALIDATE CONSTRAINT is run.';

SELECT 'Migration 039 complete: relational integrity and tenant-safe reporting hardened' AS status;
