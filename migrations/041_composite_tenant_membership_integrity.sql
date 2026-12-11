-- =====================================================
-- 041_composite_tenant_membership_integrity.sql
-- Extend same-institution relational integrity to staff and
-- teacher/author actors, not only the student-owned records.
--
-- Tenant columns are derived from authoritative parent rows.
-- Composite FKs are NOT VALID to preserve legacy data while
-- enforcing every new or changed row immediately.
-- =====================================================

DO $$
BEGIN
    IF current_user <> 'ruya_migrate' THEN
        RAISE EXCEPTION 'Migration 041 must run as ruya_migrate';
    END IF;
END;
$$;

SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '5min';

-- Add the tenant key to records whose ownership was previously
-- inferred only through a course or quiz parent.
ALTER TABLE public.assignments
    ADD COLUMN IF NOT EXISTS institution_id INTEGER
    REFERENCES public.institutions(institution_id) ON DELETE RESTRICT;
ALTER TABLE public.attendance
    ADD COLUMN IF NOT EXISTS institution_id INTEGER
    REFERENCES public.institutions(institution_id) ON DELETE RESTRICT;
ALTER TABLE public.quiz_attempts
    ADD COLUMN IF NOT EXISTS institution_id INTEGER
    REFERENCES public.institutions(institution_id) ON DELETE RESTRICT;

UPDATE public.assignments a
   SET institution_id = c.institution_id
  FROM public.courses c
 WHERE c.course_id = a.course_id
   AND a.institution_id IS NULL
   AND c.institution_id IS NOT NULL;

UPDATE public.attendance a
   SET institution_id = c.institution_id
  FROM public.courses c
 WHERE c.course_id = a.course_id
   AND a.institution_id IS NULL
   AND c.institution_id IS NOT NULL;

UPDATE public.quiz_attempts qa
   SET institution_id = q.institution_id
  FROM public.quizzes q
 WHERE q.quiz_id = qa.quiz_id
   AND qa.institution_id IS NULL
   AND q.institution_id IS NOT NULL;

-- Candidate keys used by the composite foreign keys below.
CREATE UNIQUE INDEX IF NOT EXISTS uq_quizzes_quiz_institution
    ON public.quizzes (quiz_id, institution_id);

-- Parent ownership must match the denormalized tenant key.
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.assignments'::regclass AND conname='fk_assignments_course_institution') THEN
        ALTER TABLE public.assignments
            ADD CONSTRAINT fk_assignments_course_institution
            FOREIGN KEY (course_id, institution_id)
            REFERENCES public.courses (course_id, institution_id)
            ON DELETE CASCADE NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.attendance'::regclass AND conname='fk_attendance_course_institution') THEN
        ALTER TABLE public.attendance
            ADD CONSTRAINT fk_attendance_course_institution
            FOREIGN KEY (course_id, institution_id)
            REFERENCES public.courses (course_id, institution_id)
            ON DELETE CASCADE NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.quiz_attempts'::regclass AND conname='fk_attempts_quiz_institution') THEN
        ALTER TABLE public.quiz_attempts
            ADD CONSTRAINT fk_attempts_quiz_institution
            FOREIGN KEY (quiz_id, institution_id)
            REFERENCES public.quizzes (quiz_id, institution_id)
            ON DELETE CASCADE NOT VALID;
    END IF;
END;
$$;

-- Every staff/actor reference on a tenant-owned row must belong
-- to that same institution. NULL institution_id is reserved for
-- explicitly global catalogue/announcement records.
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.institution_staff'::regclass AND conname='fk_institution_staff_membership') THEN
        ALTER TABLE public.institution_staff
            ADD CONSTRAINT fk_institution_staff_membership
            FOREIGN KEY (user_id, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.courses'::regclass AND conname='fk_courses_instructor_membership') THEN
        ALTER TABLE public.courses
            ADD CONSTRAINT fk_courses_instructor_membership
            FOREIGN KEY (instructor_id, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.assignments'::regclass AND conname='fk_assignments_teacher_membership') THEN
        ALTER TABLE public.assignments
            ADD CONSTRAINT fk_assignments_teacher_membership
            FOREIGN KEY (teacher_id, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.attendance'::regclass AND conname='fk_attendance_student_membership') THEN
        ALTER TABLE public.attendance
            ADD CONSTRAINT fk_attendance_student_membership
            FOREIGN KEY (student_id, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.attendance'::regclass AND conname='fk_attendance_teacher_membership') THEN
        ALTER TABLE public.attendance
            ADD CONSTRAINT fk_attendance_teacher_membership
            FOREIGN KEY (teacher_id, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.grades'::regclass AND conname='fk_grades_teacher_membership') THEN
        ALTER TABLE public.grades
            ADD CONSTRAINT fk_grades_teacher_membership
            FOREIGN KEY (teacher_id, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.announcements'::regclass AND conname='fk_announcements_author_membership') THEN
        ALTER TABLE public.announcements
            ADD CONSTRAINT fk_announcements_author_membership
            FOREIGN KEY (author_id, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE SET NULL (author_id) NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.payment_receipts'::regclass AND conname='fk_receipts_uploader_membership') THEN
        ALTER TABLE public.payment_receipts
            ADD CONSTRAINT fk_receipts_uploader_membership
            FOREIGN KEY (uploaded_by, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.payment_receipts'::regclass AND conname='fk_receipts_verifier_membership') THEN
        ALTER TABLE public.payment_receipts
            ADD CONSTRAINT fk_receipts_verifier_membership
            FOREIGN KEY (verified_by, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.student_requests'::regclass AND conname='fk_requests_submitter_membership') THEN
        ALTER TABLE public.student_requests
            ADD CONSTRAINT fk_requests_submitter_membership
            FOREIGN KEY (submitted_by, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.student_requests'::regclass AND conname='fk_requests_processor_membership') THEN
        ALTER TABLE public.student_requests
            ADD CONSTRAINT fk_requests_processor_membership
            FOREIGN KEY (processed_by, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.quiz_attempts'::regclass AND conname='fk_attempts_student_membership') THEN
        ALTER TABLE public.quiz_attempts
            ADD CONSTRAINT fk_attempts_student_membership
            FOREIGN KEY (student_id, institution_id)
            REFERENCES public.institution_users (user_id, institution_id)
            ON DELETE RESTRICT NOT VALID;
    END IF;
END;
$$;

CREATE INDEX IF NOT EXISTS idx_institution_staff_user_tenant
    ON public.institution_staff (user_id, institution_id);
CREATE INDEX IF NOT EXISTS idx_courses_instructor_tenant
    ON public.courses (instructor_id, institution_id);
CREATE INDEX IF NOT EXISTS idx_assignments_teacher_tenant
    ON public.assignments (teacher_id, institution_id);
CREATE INDEX IF NOT EXISTS idx_attendance_student_tenant
    ON public.attendance (student_id, institution_id);
CREATE INDEX IF NOT EXISTS idx_attendance_teacher_tenant
    ON public.attendance (teacher_id, institution_id);
CREATE INDEX IF NOT EXISTS idx_grades_teacher_tenant
    ON public.grades (teacher_id, institution_id);
CREATE INDEX IF NOT EXISTS idx_announcements_author_tenant
    ON public.announcements (author_id, institution_id);
CREATE INDEX IF NOT EXISTS idx_receipts_uploader_tenant
    ON public.payment_receipts (uploaded_by, institution_id);
CREATE INDEX IF NOT EXISTS idx_receipts_verifier_tenant
    ON public.payment_receipts (verified_by, institution_id);
CREATE INDEX IF NOT EXISTS idx_requests_submitter_tenant
    ON public.student_requests (submitted_by, institution_id);
CREATE INDEX IF NOT EXISTS idx_requests_processor_tenant
    ON public.student_requests (processed_by, institution_id);
CREATE INDEX IF NOT EXISTS idx_attempts_student_tenant
    ON public.quiz_attempts (student_id, institution_id);

-- New rows must receive their tenant key from the authoritative parent.
-- Otherwise NULL would make a MATCH SIMPLE composite FK skip validation.
CREATE OR REPLACE FUNCTION public.ruya_set_course_child_tenant_id()
RETURNS TRIGGER
LANGUAGE plpgsql
SET search_path = pg_catalog, public, pg_temp
AS $
DECLARE
    v_institution_id INTEGER;
BEGIN
    SELECT c.institution_id
      INTO v_institution_id
      FROM public.courses c
     WHERE c.course_id = NEW.course_id;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Parent course does not exist'
            USING ERRCODE = '23503';
    END IF;

    IF NEW.institution_id IS NOT NULL
       AND NEW.institution_id IS DISTINCT FROM v_institution_id THEN
        RAISE EXCEPTION 'Child institution must match its course institution'
            USING ERRCODE = '23514';
    END IF;

    NEW.institution_id := v_institution_id;
    RETURN NEW;
END;
$;

CREATE OR REPLACE FUNCTION public.ruya_set_quiz_attempt_tenant_id()
RETURNS TRIGGER
LANGUAGE plpgsql
SET search_path = pg_catalog, public, pg_temp
AS $
DECLARE
    v_institution_id INTEGER;
BEGIN
    SELECT q.institution_id
      INTO v_institution_id
      FROM public.quizzes q
     WHERE q.quiz_id = NEW.quiz_id;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Parent quiz does not exist'
            USING ERRCODE = '23503';
    END IF;

    IF NEW.institution_id IS NOT NULL
       AND NEW.institution_id IS DISTINCT FROM v_institution_id THEN
        RAISE EXCEPTION 'Attempt institution must match its quiz institution'
            USING ERRCODE = '23514';
    END IF;

    NEW.institution_id := v_institution_id;
    RETURN NEW;
END;
$;

DROP TRIGGER IF EXISTS trg_ruya_assignments_tenant_id ON public.assignments;
CREATE TRIGGER trg_ruya_assignments_tenant_id
    BEFORE INSERT OR UPDATE OF course_id, institution_id
    ON public.assignments
    FOR EACH ROW
    EXECUTE FUNCTION public.ruya_set_course_child_tenant_id();

DROP TRIGGER IF EXISTS trg_ruya_attendance_tenant_id ON public.attendance;
CREATE TRIGGER trg_ruya_attendance_tenant_id
    BEFORE INSERT OR UPDATE OF course_id, institution_id
    ON public.attendance
    FOR EACH ROW
    EXECUTE FUNCTION public.ruya_set_course_child_tenant_id();

DROP TRIGGER IF EXISTS trg_ruya_quiz_attempt_tenant_id ON public.quiz_attempts;
CREATE TRIGGER trg_ruya_quiz_attempt_tenant_id
    BEFORE INSERT OR UPDATE OF quiz_id, institution_id
    ON public.quiz_attempts
    FOR EACH ROW
    EXECUTE FUNCTION public.ruya_set_quiz_attempt_tenant_id();

REVOKE ALL ON FUNCTION public.ruya_set_course_child_tenant_id() FROM PUBLIC;
REVOKE ALL ON FUNCTION public.ruya_set_quiz_attempt_tenant_id() FROM PUBLIC;

SELECT 'Migration 041 complete: tenant membership foreign keys extended to staff and actors' AS status;
