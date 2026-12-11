-- =====================================================
-- 038_postgres_tenant_rls.sql
-- Enforce institution isolation inside PostgreSQL.
--
-- Runtime connections must set transaction-local:
--   ruya.tenant_id, ruya.tenant_bypass, ruya.user_id
-- The Database layer applies these to both primary and read-replica
-- connections. Missing context fails closed. ruya_migrate remains able
-- to perform controlled schema/data migrations.
-- =====================================================

DO $$
DECLARE
    item RECORD;
    tenant_expr TEXT :=
        "NULLIF(current_setting('ruya.tenant_id', true), '')::integer";
    bypass_expr TEXT :=
        "(current_user = 'ruya_migrate' OR current_setting('ruya.tenant_bypass', true) = 'on')";
BEGIN
    -- Every public table that explicitly carries institution_id is scoped.
    -- This also covers optional SaaS and queue tables added by later migrations.
    FOR item IN
        SELECT DISTINCT c.relname AS table_name
        FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid
        WHERE n.nspname = 'public'
          AND c.relkind IN ('r', 'p')
          AND a.attname = 'institution_id'
          AND a.attnum > 0
          AND NOT a.attisdropped
          AND c.relname <> 'courses'
    LOOP
        EXECUTE format('ALTER TABLE public.%I ENABLE ROW LEVEL SECURITY', item.table_name);
        EXECUTE format('ALTER TABLE public.%I FORCE ROW LEVEL SECURITY', item.table_name);
        EXECUTE format('DROP POLICY IF EXISTS ruya_tenant_isolation ON public.%I', item.table_name);
        EXECUTE format(
            'CREATE POLICY ruya_tenant_isolation ON public.%I
             USING (%s OR (institution_id = %s))
             WITH CHECK (%s OR (institution_id = %s))',
            item.table_name, bypass_expr, tenant_expr, bypass_expr, tenant_expr
        );
    END LOOP;

    -- Courses may contain deliberately public, institution-neutral catalogue
    -- entries. Those are readable, but only an admin/migration role may create
    -- or modify a global course.
    ALTER TABLE public.courses ENABLE ROW LEVEL SECURITY;
    ALTER TABLE public.courses FORCE ROW LEVEL SECURITY;
    DROP POLICY IF EXISTS courses_app_access ON public.courses;
    DROP POLICY IF EXISTS ruya_courses_select ON public.courses;
    DROP POLICY IF EXISTS ruya_courses_insert ON public.courses;
    DROP POLICY IF EXISTS ruya_courses_update ON public.courses;
    DROP POLICY IF EXISTS ruya_courses_delete ON public.courses;

    CREATE POLICY ruya_courses_select ON public.courses
        FOR SELECT
        USING (
            bypass_expr
            OR institution_id = tenant_expr
            OR (institution_id IS NULL AND access_type = 'public')
        );
    CREATE POLICY ruya_courses_insert ON public.courses
        FOR INSERT
        WITH CHECK (bypass_expr OR institution_id = tenant_expr);
    CREATE POLICY ruya_courses_update ON public.courses
        FOR UPDATE
        USING (bypass_expr OR institution_id = tenant_expr)
        WITH CHECK (bypass_expr OR institution_id = tenant_expr);
    CREATE POLICY ruya_courses_delete ON public.courses
        FOR DELETE
        USING (bypass_expr OR institution_id = tenant_expr);

    -- A user account can be created while onboarding a tenant member, before
    -- its membership row exists. Reads and subsequent mutations require an
    -- actual membership in the current institution.
    ALTER TABLE public.users ENABLE ROW LEVEL SECURITY;
    ALTER TABLE public.users FORCE ROW LEVEL SECURITY;
    DROP POLICY IF EXISTS users_app_access ON public.users;
    DROP POLICY IF EXISTS ruya_users_select ON public.users;
    DROP POLICY IF EXISTS ruya_users_insert ON public.users;
    DROP POLICY IF EXISTS ruya_users_update ON public.users;
    DROP POLICY IF EXISTS ruya_users_delete ON public.users;

    CREATE POLICY ruya_users_select ON public.users
        FOR SELECT
        USING (
            bypass_expr
            OR EXISTS (
                SELECT 1 FROM public.institution_users iu
                WHERE iu.user_id = users.user_id
                  AND iu.institution_id = tenant_expr
            )
        );
    CREATE POLICY ruya_users_insert ON public.users
        FOR INSERT
        WITH CHECK (bypass_expr OR tenant_expr IS NOT NULL);
    CREATE POLICY ruya_users_update ON public.users
        FOR UPDATE
        USING (
            bypass_expr
            OR EXISTS (
                SELECT 1 FROM public.institution_users iu
                WHERE iu.user_id = users.user_id
                  AND iu.institution_id = tenant_expr
            )
        )
        WITH CHECK (
            bypass_expr
            OR EXISTS (
                SELECT 1 FROM public.institution_users iu
                WHERE iu.user_id = users.user_id
                  AND iu.institution_id = tenant_expr
            )
        );
    CREATE POLICY ruya_users_delete ON public.users
        FOR DELETE
        USING (
            bypass_expr
            OR EXISTS (
                SELECT 1 FROM public.institution_users iu
                WHERE iu.user_id = users.user_id
                  AND iu.institution_id = tenant_expr
            )
        );

    -- Parent/student relationships are visible only when both participants
    -- are members of the same active tenant context.
    IF to_regclass('public.parent_student') IS NOT NULL THEN
        ALTER TABLE public.parent_student ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.parent_student FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_parent_student_tenant ON public.parent_student;
        CREATE POLICY ruya_parent_student_tenant ON public.parent_student
            USING (
                bypass_expr
                OR EXISTS (
                    SELECT 1
                    FROM public.institution_users p
                    JOIN public.institution_users s
                      ON s.institution_id = p.institution_id
                    WHERE p.user_id = parent_student.parent_id
                      AND s.user_id = parent_student.student_id
                      AND p.institution_id = tenant_expr
                )
            )
            WITH CHECK (
                bypass_expr
                OR EXISTS (
                    SELECT 1
                    FROM public.institution_users p
                    JOIN public.institution_users s
                      ON s.institution_id = p.institution_id
                    WHERE p.user_id = parent_student.parent_id
                      AND s.user_id = parent_student.student_id
                      AND p.institution_id = tenant_expr
                )
            );
    END IF;

    -- Child records without their own institution_id inherit ownership from
    -- the parent course. The policy is applied only where the table exists.
    IF to_regclass('public.course_sections') IS NOT NULL THEN
        ALTER TABLE public.course_sections ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.course_sections FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_course_child_tenant ON public.course_sections;
        CREATE POLICY ruya_course_child_tenant ON public.course_sections
            USING (bypass_expr OR EXISTS (
                SELECT 1 FROM public.courses c
                WHERE c.course_id = course_sections.course_id
                  AND (c.institution_id = tenant_expr OR (c.institution_id IS NULL AND c.access_type = 'public'))
            ))
            WITH CHECK (bypass_expr OR EXISTS (
                SELECT 1 FROM public.courses c
                WHERE c.course_id = course_sections.course_id
                  AND c.institution_id = tenant_expr
            ));
    END IF;

    IF to_regclass('public.lessons') IS NOT NULL THEN
        ALTER TABLE public.lessons ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.lessons FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_course_child_tenant ON public.lessons;
        CREATE POLICY ruya_course_child_tenant ON public.lessons
            USING (bypass_expr OR EXISTS (
                SELECT 1 FROM public.courses c
                WHERE c.course_id = lessons.course_id
                  AND (c.institution_id = tenant_expr OR (c.institution_id IS NULL AND c.access_type = 'public'))
            ))
            WITH CHECK (bypass_expr OR EXISTS (
                SELECT 1 FROM public.courses c
                WHERE c.course_id = lessons.course_id AND c.institution_id = tenant_expr
            ));
    END IF;

    IF to_regclass('public.assignments') IS NOT NULL THEN
        ALTER TABLE public.assignments ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.assignments FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_course_child_tenant ON public.assignments;
        CREATE POLICY ruya_course_child_tenant ON public.assignments
            USING (bypass_expr OR EXISTS (
                SELECT 1 FROM public.courses c
                WHERE c.course_id = assignments.course_id
                  AND (c.institution_id = tenant_expr OR (c.institution_id IS NULL AND c.access_type = 'public'))
            ))
            WITH CHECK (bypass_expr OR EXISTS (
                SELECT 1 FROM public.courses c
                WHERE c.course_id = assignments.course_id AND c.institution_id = tenant_expr
            ));
    END IF;

    IF to_regclass('public.quiz_questions') IS NOT NULL THEN
        ALTER TABLE public.quiz_questions ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.quiz_questions FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_quiz_child_tenant ON public.quiz_questions;
        CREATE POLICY ruya_quiz_child_tenant ON public.quiz_questions
            USING (bypass_expr OR EXISTS (
                SELECT 1 FROM public.quizzes q
                JOIN public.courses c ON c.course_id = q.course_id
                WHERE q.quiz_id = quiz_questions.quiz_id
                  AND (c.institution_id = tenant_expr OR (c.institution_id IS NULL AND c.access_type = 'public'))
            ))
            WITH CHECK (bypass_expr OR EXISTS (
                SELECT 1 FROM public.quizzes q
                JOIN public.courses c ON c.course_id = q.course_id
                WHERE q.quiz_id = quiz_questions.quiz_id AND c.institution_id = tenant_expr
            ));
    END IF;

    IF to_regclass('public.quiz_attempts') IS NOT NULL THEN
        ALTER TABLE public.quiz_attempts ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.quiz_attempts FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_quiz_child_tenant ON public.quiz_attempts;
        CREATE POLICY ruya_quiz_child_tenant ON public.quiz_attempts
            USING (bypass_expr OR EXISTS (
                SELECT 1 FROM public.quizzes q
                JOIN public.courses c ON c.course_id = q.course_id
                JOIN public.institution_users iu ON iu.user_id = quiz_attempts.student_id
                                                  AND iu.institution_id = c.institution_id
                WHERE q.quiz_id = quiz_attempts.quiz_id
                  AND c.institution_id = tenant_expr
            ))
            WITH CHECK (bypass_expr OR EXISTS (
                SELECT 1 FROM public.quizzes q
                JOIN public.courses c ON c.course_id = q.course_id
                JOIN public.institution_users iu ON iu.user_id = quiz_attempts.student_id
                                                  AND iu.institution_id = c.institution_id
                WHERE q.quiz_id = quiz_attempts.quiz_id
                  AND c.institution_id = tenant_expr
            ));
    END IF;

    IF to_regclass('public.attendance') IS NOT NULL THEN
        ALTER TABLE public.attendance ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.attendance FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_course_child_tenant ON public.attendance;
        CREATE POLICY ruya_course_child_tenant ON public.attendance
            USING (bypass_expr OR EXISTS (
                SELECT 1 FROM public.courses c
                JOIN public.institution_users iu ON iu.user_id = attendance.student_id
                                                  AND iu.institution_id = c.institution_id
                WHERE c.course_id = attendance.course_id AND c.institution_id = tenant_expr
            ))
            WITH CHECK (bypass_expr OR EXISTS (
                SELECT 1 FROM public.courses c
                JOIN public.institution_users iu ON iu.user_id = attendance.student_id
                                                  AND iu.institution_id = c.institution_id
                WHERE c.course_id = attendance.course_id AND c.institution_id = tenant_expr
            ));
    END IF;

    IF to_regclass('public.lesson_progress') IS NOT NULL THEN
        ALTER TABLE public.lesson_progress ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.lesson_progress FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_course_child_tenant ON public.lesson_progress;
        CREATE POLICY ruya_course_child_tenant ON public.lesson_progress
            USING (bypass_expr OR EXISTS (
                SELECT 1 FROM public.lessons l
                JOIN public.courses c ON c.course_id = l.course_id
                JOIN public.institution_users iu ON iu.user_id = lesson_progress.student_id
                                                  AND iu.institution_id = c.institution_id
                WHERE l.lesson_id = lesson_progress.lesson_id AND c.institution_id = tenant_expr
            ))
            WITH CHECK (bypass_expr OR EXISTS (
                SELECT 1 FROM public.lessons l
                JOIN public.courses c ON c.course_id = l.course_id
                JOIN public.institution_users iu ON iu.user_id = lesson_progress.student_id
                                                  AND iu.institution_id = c.institution_id
                WHERE l.lesson_id = lesson_progress.lesson_id AND c.institution_id = tenant_expr
            ));
    END IF;

    IF to_regclass('public.assignment_submissions') IS NOT NULL THEN
        ALTER TABLE public.assignment_submissions ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.assignment_submissions FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_course_child_tenant ON public.assignment_submissions;
        CREATE POLICY ruya_course_child_tenant ON public.assignment_submissions
            USING (bypass_expr OR EXISTS (
                SELECT 1 FROM public.assignments a
                JOIN public.courses c ON c.course_id = a.course_id
                JOIN public.institution_users iu ON iu.user_id = assignment_submissions.student_id
                                                  AND iu.institution_id = c.institution_id
                WHERE a.assignment_id = assignment_submissions.assignment_id
                  AND c.institution_id = tenant_expr
            ))
            WITH CHECK (bypass_expr OR EXISTS (
                SELECT 1 FROM public.assignments a
                JOIN public.courses c ON c.course_id = a.course_id
                JOIN public.institution_users iu ON iu.user_id = assignment_submissions.student_id
                                                  AND iu.institution_id = c.institution_id
                WHERE a.assignment_id = assignment_submissions.assignment_id
                  AND c.institution_id = tenant_expr
            ));
    END IF;

    IF to_regclass('public.certificates') IS NOT NULL THEN
        ALTER TABLE public.certificates ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.certificates FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_course_child_tenant ON public.certificates;
        CREATE POLICY ruya_course_child_tenant ON public.certificates
            USING (bypass_expr OR EXISTS (
                SELECT 1 FROM public.courses c
                JOIN public.institution_users iu ON iu.user_id = certificates.student_id
                                                  AND iu.institution_id = c.institution_id
                WHERE c.course_id = certificates.course_id AND c.institution_id = tenant_expr
            ))
            WITH CHECK (bypass_expr OR EXISTS (
                SELECT 1 FROM public.courses c
                JOIN public.institution_users iu ON iu.user_id = certificates.student_id
                                                  AND iu.institution_id = c.institution_id
                WHERE c.course_id = certificates.course_id AND c.institution_id = tenant_expr
            ));
    END IF;

    IF to_regclass('public.notifications') IS NOT NULL THEN
        ALTER TABLE public.notifications ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.notifications FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_user_notifications ON public.notifications;
        CREATE POLICY ruya_user_notifications ON public.notifications
            USING (
                bypass_expr
                OR user_id = NULLIF(current_setting('ruya.user_id', true), '')::integer
            )
            WITH CHECK (
                bypass_expr
                OR user_id = NULLIF(current_setting('ruya.user_id', true), '')::integer
            );
    END IF;

    IF to_regclass('public.activity_log') IS NOT NULL THEN
        ALTER TABLE public.activity_log ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.activity_log FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_activity_log_tenant ON public.activity_log;
        CREATE POLICY ruya_activity_log_tenant ON public.activity_log
            USING (
                bypass_expr
                OR EXISTS (
                    SELECT 1 FROM public.institution_users iu
                    WHERE iu.user_id = activity_log.user_id
                      AND iu.institution_id = tenant_expr
                )
            )
            WITH CHECK (
                bypass_expr
                OR EXISTS (
                    SELECT 1 FROM public.institution_users iu
                    WHERE iu.user_id = activity_log.user_id
                      AND iu.institution_id = tenant_expr
                )
            );
    END IF;
END;
$$;

SELECT 'Migration 038 complete: PostgreSQL tenant RLS policies enabled' AS status;
