-- =====================================================
-- 038_postgres_tenant_rls.sql
-- Enforce institution isolation inside PostgreSQL.
--
-- Runtime connections set transaction-local ruya.tenant_id,
-- ruya.tenant_bypass and ruya.user_id through core/Database.php.
-- Missing context fails closed. The dedicated migration role retains
-- controlled access for forward-only schema/data migrations.
-- =====================================================

CREATE OR REPLACE FUNCTION public.ruya_rls_tenant_id()
RETURNS INTEGER
LANGUAGE SQL
STABLE
PARALLEL SAFE
AS $$
    SELECT NULLIF(current_setting('ruya.tenant_id', true), '')::INTEGER
$$;

CREATE OR REPLACE FUNCTION public.ruya_rls_bypass()
RETURNS BOOLEAN
LANGUAGE SQL
STABLE
PARALLEL SAFE
AS $ruya_bypass_fn$
    SELECT current_user = 'ruya_migrate'
        OR current_setting('ruya.tenant_bypass', true) = 'on'
$ruya_bypass_fn$;

REVOKE ALL ON FUNCTION public.ruya_rls_tenant_id() FROM PUBLIC;
REVOKE ALL ON FUNCTION public.ruya_rls_bypass() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION public.ruya_rls_tenant_id() TO ruya_app, ruya_readonly, ruya_migrate;
GRANT EXECUTE ON FUNCTION public.ruya_rls_bypass() TO ruya_app, ruya_readonly, ruya_migrate;

-- Authentication identity role: read identities/memberships, create identities,
-- and perform only the narrow password-reset/token-revocation updates.
GRANT SELECT, INSERT ON public.users TO ruya_auth;
GRANT USAGE, SELECT ON SEQUENCE users_user_id_seq TO ruya_auth;
GRANT USAGE, SELECT ON SEQUENCE institution_users_id_seq TO ruya_auth;
GRANT SELECT, INSERT ON public.institution_users TO ruya_auth;
GRANT SELECT ON public.roles, public.api_tokens, public.password_resets TO ruya_auth;
GRANT DELETE ON public.password_resets TO ruya_auth;
GRANT UPDATE (password, updated_at) ON public.users TO ruya_auth;
GRANT UPDATE (is_revoked) ON public.api_tokens TO ruya_auth;
REVOKE INSERT, DELETE ON public.users FROM ruya_app;

DO $ruya_rls_migration$
DECLARE
    item RECORD;
BEGIN

    -- Backfill legacy tenant ownership only when membership is unambiguous.
    WITH unique_student_membership AS (
        SELECT user_id, MIN(institution_id) AS institution_id
        FROM public.institution_users
        WHERE role_in_inst = 'student'
        GROUP BY user_id
        HAVING COUNT(DISTINCT institution_id) = 1
    )
    UPDATE public.payment_receipts pr
       SET institution_id = m.institution_id
      FROM unique_student_membership m
     WHERE pr.student_id = m.user_id AND pr.institution_id IS NULL;

    WITH unique_student_membership AS (
        SELECT user_id, MIN(institution_id) AS institution_id
        FROM public.institution_users
        WHERE role_in_inst = 'student'
        GROUP BY user_id
        HAVING COUNT(DISTINCT institution_id) = 1
    )
    UPDATE public.student_requests sr
       SET institution_id = m.institution_id
      FROM unique_student_membership m
     WHERE sr.student_id = m.user_id AND sr.institution_id IS NULL;

    WITH unique_user_membership AS (
        SELECT user_id, MIN(institution_id) AS institution_id
        FROM public.institution_users
        GROUP BY user_id
        HAVING COUNT(DISTINCT institution_id) = 1
    )
    UPDATE public.audit_logs al
       SET institution_id = m.institution_id
      FROM unique_user_membership m
     WHERE al.user_id = m.user_id AND al.institution_id IS NULL;

    WITH unique_user_membership AS (
        SELECT user_id, MIN(institution_id) AS institution_id
        FROM public.institution_users
        GROUP BY user_id
        HAVING COUNT(DISTINCT institution_id) = 1
    )
    UPDATE public.upload_audit_log ul
       SET institution_id = m.institution_id
      FROM unique_user_membership m
     WHERE ul.user_id = m.user_id AND ul.institution_id IS NULL;
    -- Automatically cover every public table that carries institution_id,
    -- including tenant tables introduced by previous SaaS/job migrations.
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
          AND c.relname NOT IN ('courses', 'institution_users')
    LOOP
        EXECUTE format('ALTER TABLE public.%I ENABLE ROW LEVEL SECURITY', item.table_name);
        EXECUTE format('ALTER TABLE public.%I FORCE ROW LEVEL SECURITY', item.table_name);
        EXECUTE format('DROP POLICY IF EXISTS ruya_tenant_isolation ON public.%I', item.table_name);
        EXECUTE format(
            'CREATE POLICY ruya_tenant_isolation ON public.%I
             USING (public.ruya_rls_bypass() OR institution_id = public.ruya_rls_tenant_id())
             WITH CHECK (public.ruya_rls_bypass() OR institution_id = public.ruya_rls_tenant_id())',
            item.table_name
        );
    END LOOP;

    -- Anonymous authentication/security events may be written with no tenant,
    -- but remain unreadable to tenant roles. Tenant-scoped audit rows use the
    -- automatic institution_id policy above.
    IF to_regclass('public.audit_logs') IS NOT NULL THEN
        DROP POLICY IF EXISTS ruya_audit_log_system_insert ON public.audit_logs;
        CREATE POLICY ruya_audit_log_system_insert ON public.audit_logs
            FOR INSERT TO ruya_app
            WITH CHECK (institution_id IS NULL);
    END IF;

    -- Institution-neutral announcements targeted to everyone remain readable.
    IF to_regclass('public.announcements') IS NOT NULL THEN
        DROP POLICY IF EXISTS ruya_global_announcements_select ON public.announcements;
        CREATE POLICY ruya_global_announcements_select ON public.announcements
            FOR SELECT
            USING (
                public.ruya_rls_bypass()
                OR (institution_id IS NULL AND target_role = 'all')
            );
    END IF;

    -- Public catalogue courses are readable without an institution, but
    -- tenant users cannot create or mutate institution-neutral courses.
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
            public.ruya_rls_bypass()
            OR institution_id = public.ruya_rls_tenant_id()
            OR (institution_id IS NULL AND access_type = 'public')
        );
    CREATE POLICY ruya_courses_insert ON public.courses
        FOR INSERT
        WITH CHECK (public.ruya_rls_bypass() OR institution_id = public.ruya_rls_tenant_id());
    CREATE POLICY ruya_courses_update ON public.courses
        FOR UPDATE
        USING (public.ruya_rls_bypass() OR institution_id = public.ruya_rls_tenant_id())
        WITH CHECK (public.ruya_rls_bypass() OR institution_id = public.ruya_rls_tenant_id());
    CREATE POLICY ruya_courses_delete ON public.courses
        FOR DELETE
        USING (public.ruya_rls_bypass() OR institution_id = public.ruya_rls_tenant_id());

    -- Membership rows are tenant-scoped, with one narrow authentication
    -- exception: an authenticated user may read their own membership rows
    -- before the request has selected an institution. Writes still require
    -- the active tenant (or explicit privileged bypass).
    ALTER TABLE public.institution_users ENABLE ROW LEVEL SECURITY;
    ALTER TABLE public.institution_users FORCE ROW LEVEL SECURITY;
    DROP POLICY IF EXISTS ruya_tenant_isolation ON public.institution_users;
    DROP POLICY IF EXISTS ruya_institution_membership ON public.institution_users;
    DROP POLICY IF EXISTS ruya_institution_membership_select ON public.institution_users;
    DROP POLICY IF EXISTS ruya_institution_membership_insert ON public.institution_users;
    DROP POLICY IF EXISTS ruya_institution_membership_update ON public.institution_users;
    DROP POLICY IF EXISTS ruya_institution_membership_delete ON public.institution_users;
    DROP POLICY IF EXISTS ruya_institution_auth_select ON public.institution_users;
    DROP POLICY IF EXISTS ruya_institution_auth_insert ON public.institution_users;
    CREATE POLICY ruya_institution_auth_select ON public.institution_users
        FOR SELECT TO ruya_auth USING (true);
    CREATE POLICY ruya_institution_auth_insert ON public.institution_users
        FOR INSERT TO ruya_auth WITH CHECK (true);
    CREATE POLICY ruya_institution_membership_select ON public.institution_users
        FOR SELECT TO ruya_app
        USING (
            public.ruya_rls_bypass()
            OR institution_id = public.ruya_rls_tenant_id()
            OR user_id = NULLIF(current_setting('ruya.user_id', true), '')::integer
        );
    CREATE POLICY ruya_institution_membership_insert ON public.institution_users
        FOR INSERT
        WITH CHECK (
            public.ruya_rls_bypass()
            OR institution_id = public.ruya_rls_tenant_id()
        );
    CREATE POLICY ruya_institution_membership_update ON public.institution_users
        FOR UPDATE
        USING (
            public.ruya_rls_bypass()
            OR institution_id = public.ruya_rls_tenant_id()
        )
        WITH CHECK (
            public.ruya_rls_bypass()
            OR institution_id = public.ruya_rls_tenant_id()
        );
    CREATE POLICY ruya_institution_membership_delete ON public.institution_users
        FOR DELETE
        USING (
            public.ruya_rls_bypass()
            OR institution_id = public.ruya_rls_tenant_id()
        );

    -- Global identity is protected by a dedicated non-BYPASSRLS authentication
    -- role. Web requests can read/update only users who belong to the active
    -- tenant; ruya_auth can resolve identity during login and create accounts.
    ALTER TABLE public.users ENABLE ROW LEVEL SECURITY;
    ALTER TABLE public.users FORCE ROW LEVEL SECURITY;
    DROP POLICY IF EXISTS users_app_access ON public.users;
    DROP POLICY IF EXISTS ruya_users_auth_select ON public.users;
    DROP POLICY IF EXISTS ruya_users_auth_insert ON public.users;
    DROP POLICY IF EXISTS ruya_users_auth_update ON public.users;
    DROP POLICY IF EXISTS ruya_users_app_select ON public.users;
    DROP POLICY IF EXISTS ruya_users_app_update ON public.users;
    DROP POLICY IF EXISTS ruya_users_migration_access ON public.users;

    CREATE POLICY ruya_users_migration_access ON public.users
        FOR ALL TO ruya_migrate USING (true) WITH CHECK (true);
    CREATE POLICY ruya_users_auth_select ON public.users
        FOR SELECT TO ruya_auth USING (true);
    CREATE POLICY ruya_users_auth_insert ON public.users
        FOR INSERT TO ruya_auth WITH CHECK (true);
    CREATE POLICY ruya_users_auth_update ON public.users
        FOR UPDATE TO ruya_auth USING (true) WITH CHECK (true);
    CREATE POLICY ruya_users_app_select ON public.users
        FOR SELECT TO ruya_app
        USING (
            public.ruya_rls_bypass()
            OR EXISTS (
                SELECT 1 FROM public.institution_users iu
                WHERE iu.user_id = users.user_id
                  AND iu.institution_id = public.ruya_rls_tenant_id()
            )
        );
    CREATE POLICY ruya_users_app_update ON public.users
        FOR UPDATE TO ruya_app
        USING (
            public.ruya_rls_bypass()
            OR EXISTS (
                SELECT 1 FROM public.institution_users iu
                WHERE iu.user_id = users.user_id
                  AND iu.institution_id = public.ruya_rls_tenant_id()
            )
        )
        WITH CHECK (
            public.ruya_rls_bypass()
            OR EXISTS (
                SELECT 1 FROM public.institution_users iu
                WHERE iu.user_id = users.user_id
                  AND iu.institution_id = public.ruya_rls_tenant_id()
            )
        );
    
    -- A parent/student relationship is tenant-visible only if both people
    -- are members of the same institution.
    IF to_regclass('public.parent_student') IS NOT NULL THEN
        ALTER TABLE public.parent_student ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.parent_student FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_parent_student_tenant ON public.parent_student;
        CREATE POLICY ruya_parent_student_tenant ON public.parent_student
            USING (
                public.ruya_rls_bypass()
                OR EXISTS (
                    SELECT 1
                    FROM public.institution_users p
                    JOIN public.institution_users s ON s.institution_id = p.institution_id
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
                    JOIN public.institution_users s ON s.institution_id = p.institution_id
                    WHERE p.user_id = parent_student.parent_id
                      AND s.user_id = parent_student.student_id
                      AND p.institution_id = public.ruya_rls_tenant_id()
                )
            );
    END IF;

    -- Course-owned child tables without a direct institution_id column.
    IF to_regclass('public.course_sections') IS NOT NULL THEN
        ALTER TABLE public.course_sections ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.course_sections FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_course_child_tenant ON public.course_sections;
        CREATE POLICY ruya_course_child_tenant ON public.course_sections
            USING (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.courses c
                WHERE c.course_id = course_sections.course_id
                  AND (c.institution_id = public.ruya_rls_tenant_id()
                       OR (c.institution_id IS NULL AND c.access_type = 'public'))
            ))
            WITH CHECK (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.courses c
                WHERE c.course_id = course_sections.course_id
                  AND c.institution_id = public.ruya_rls_tenant_id()
            ));
    END IF;

    IF to_regclass('public.lessons') IS NOT NULL THEN
        ALTER TABLE public.lessons ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.lessons FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_course_child_tenant ON public.lessons;
        CREATE POLICY ruya_course_child_tenant ON public.lessons
            USING (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.courses c
                WHERE c.course_id = lessons.course_id
                  AND (c.institution_id = public.ruya_rls_tenant_id()
                       OR (c.institution_id IS NULL AND c.access_type = 'public'))
            ))
            WITH CHECK (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.courses c
                WHERE c.course_id = lessons.course_id
                  AND c.institution_id = public.ruya_rls_tenant_id()
            ));
    END IF;

    IF to_regclass('public.assignments') IS NOT NULL THEN
        ALTER TABLE public.assignments ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.assignments FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_course_child_tenant ON public.assignments;
        CREATE POLICY ruya_course_child_tenant ON public.assignments
            USING (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.courses c
                WHERE c.course_id = assignments.course_id
                  AND (c.institution_id = public.ruya_rls_tenant_id()
                       OR (c.institution_id IS NULL AND c.access_type = 'public'))
            ))
            WITH CHECK (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.courses c
                WHERE c.course_id = assignments.course_id
                  AND c.institution_id = public.ruya_rls_tenant_id()
            ));
    END IF;

    IF to_regclass('public.quiz_questions') IS NOT NULL THEN
        ALTER TABLE public.quiz_questions ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.quiz_questions FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_quiz_child_tenant ON public.quiz_questions;
        CREATE POLICY ruya_quiz_child_tenant ON public.quiz_questions
            USING (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.quizzes q
                JOIN public.courses c ON c.course_id = q.course_id
                WHERE q.quiz_id = quiz_questions.quiz_id
                  AND (c.institution_id = public.ruya_rls_tenant_id()
                       OR (c.institution_id IS NULL AND c.access_type = 'public'))
            ))
            WITH CHECK (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.quizzes q
                JOIN public.courses c ON c.course_id = q.course_id
                WHERE q.quiz_id = quiz_questions.quiz_id
                  AND c.institution_id = public.ruya_rls_tenant_id()
            ));
    END IF;

    IF to_regclass('public.quiz_attempts') IS NOT NULL THEN
        ALTER TABLE public.quiz_attempts ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.quiz_attempts FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_quiz_child_tenant ON public.quiz_attempts;
        CREATE POLICY ruya_quiz_child_tenant ON public.quiz_attempts
            USING (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.quizzes q
                JOIN public.courses c ON c.course_id = q.course_id
                JOIN public.institution_users iu
                  ON iu.user_id = quiz_attempts.student_id
                 AND iu.institution_id = c.institution_id
                WHERE q.quiz_id = quiz_attempts.quiz_id
                  AND c.institution_id = public.ruya_rls_tenant_id()
            ))
            WITH CHECK (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.quizzes q
                JOIN public.courses c ON c.course_id = q.course_id
                JOIN public.institution_users iu
                  ON iu.user_id = quiz_attempts.student_id
                 AND iu.institution_id = c.institution_id
                WHERE q.quiz_id = quiz_attempts.quiz_id
                  AND c.institution_id = public.ruya_rls_tenant_id()
            ));
    END IF;

    IF to_regclass('public.attendance') IS NOT NULL THEN
        ALTER TABLE public.attendance ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.attendance FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_course_child_tenant ON public.attendance;
        CREATE POLICY ruya_course_child_tenant ON public.attendance
            USING (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.courses c
                JOIN public.institution_users iu
                  ON iu.user_id = attendance.student_id
                 AND iu.institution_id = c.institution_id
                WHERE c.course_id = attendance.course_id
                  AND c.institution_id = public.ruya_rls_tenant_id()
            ))
            WITH CHECK (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.courses c
                JOIN public.institution_users iu
                  ON iu.user_id = attendance.student_id
                 AND iu.institution_id = c.institution_id
                WHERE c.course_id = attendance.course_id
                  AND c.institution_id = public.ruya_rls_tenant_id()
            ));
    END IF;

    IF to_regclass('public.lesson_progress') IS NOT NULL THEN
        ALTER TABLE public.lesson_progress ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.lesson_progress FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_course_child_tenant ON public.lesson_progress;
        CREATE POLICY ruya_course_child_tenant ON public.lesson_progress
            USING (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.lessons l
                JOIN public.courses c ON c.course_id = l.course_id
                JOIN public.institution_users iu
                  ON iu.user_id = lesson_progress.student_id
                 AND iu.institution_id = c.institution_id
                WHERE l.lesson_id = lesson_progress.lesson_id
                  AND c.institution_id = public.ruya_rls_tenant_id()
            ))
            WITH CHECK (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.lessons l
                JOIN public.courses c ON c.course_id = l.course_id
                JOIN public.institution_users iu
                  ON iu.user_id = lesson_progress.student_id
                 AND iu.institution_id = c.institution_id
                WHERE l.lesson_id = lesson_progress.lesson_id
                  AND c.institution_id = public.ruya_rls_tenant_id()
            ));
    END IF;

    IF to_regclass('public.assignment_submissions') IS NOT NULL THEN
        ALTER TABLE public.assignment_submissions ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.assignment_submissions FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_course_child_tenant ON public.assignment_submissions;
        CREATE POLICY ruya_course_child_tenant ON public.assignment_submissions
            USING (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.assignments a
                JOIN public.courses c ON c.course_id = a.course_id
                JOIN public.institution_users iu
                  ON iu.user_id = assignment_submissions.student_id
                 AND iu.institution_id = c.institution_id
                WHERE a.assignment_id = assignment_submissions.assignment_id
                  AND c.institution_id = public.ruya_rls_tenant_id()
            ))
            WITH CHECK (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.assignments a
                JOIN public.courses c ON c.course_id = a.course_id
                JOIN public.institution_users iu
                  ON iu.user_id = assignment_submissions.student_id
                 AND iu.institution_id = c.institution_id
                WHERE a.assignment_id = assignment_submissions.assignment_id
                  AND c.institution_id = public.ruya_rls_tenant_id()
            ));
    END IF;

    IF to_regclass('public.certificates') IS NOT NULL THEN
        ALTER TABLE public.certificates ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.certificates FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_course_child_tenant ON public.certificates;
        CREATE POLICY ruya_course_child_tenant ON public.certificates
            USING (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.courses c
                JOIN public.institution_users iu
                  ON iu.user_id = certificates.student_id
                 AND iu.institution_id = c.institution_id
                WHERE c.course_id = certificates.course_id
                  AND c.institution_id = public.ruya_rls_tenant_id()
            ))
            WITH CHECK (public.ruya_rls_bypass() OR EXISTS (
                SELECT 1 FROM public.courses c
                JOIN public.institution_users iu
                  ON iu.user_id = certificates.student_id
                 AND iu.institution_id = c.institution_id
                WHERE c.course_id = certificates.course_id
                  AND c.institution_id = public.ruya_rls_tenant_id()
            ));
    END IF;

    IF to_regclass('public.notifications') IS NOT NULL THEN
        ALTER TABLE public.notifications ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.notifications FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_user_notifications ON public.notifications;
        CREATE POLICY ruya_user_notifications ON public.notifications
            USING (
                public.ruya_rls_bypass()
                OR EXISTS (
                    SELECT 1 FROM public.institution_users iu
                    WHERE iu.user_id = notifications.user_id
                      AND iu.institution_id = public.ruya_rls_tenant_id()
                )
            )
            WITH CHECK (
                public.ruya_rls_bypass()
                OR EXISTS (
                    SELECT 1 FROM public.institution_users iu
                    WHERE iu.user_id = notifications.user_id
                      AND iu.institution_id = public.ruya_rls_tenant_id()
                )
            );
    END IF;

    -- process_audit_log is a global operational log, not tenant-owned.
    -- It deliberately remains outside tenant RLS.

    IF to_regclass('public.security_events') IS NOT NULL THEN
        ALTER TABLE public.security_events ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.security_events FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_security_events_tenant ON public.security_events;
        DROP POLICY IF EXISTS ruya_security_events_insert ON public.security_events;
        CREATE POLICY ruya_security_events_tenant ON public.security_events
            FOR SELECT
            USING (
                public.ruya_rls_bypass()
                OR EXISTS (
                    SELECT 1 FROM public.institution_users iu
                    WHERE iu.user_id = security_events.user_id
                      AND iu.institution_id = public.ruya_rls_tenant_id()
                )
            );
        CREATE POLICY ruya_security_events_insert ON public.security_events
            FOR INSERT
            WITH CHECK (
                public.ruya_rls_bypass()
                OR user_id IS NULL
                OR EXISTS (
                    SELECT 1 FROM public.institution_users iu
                    WHERE iu.user_id = security_events.user_id
                      AND iu.institution_id = public.ruya_rls_tenant_id()
                )
            );
    END IF;

    IF to_regclass('public.activity_log_legacy') IS NOT NULL THEN
        ALTER TABLE public.activity_log_legacy ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.activity_log_legacy FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_activity_log_tenant ON public.activity_log_legacy;
        CREATE POLICY ruya_activity_log_tenant ON public.activity_log_legacy
            USING (
                public.ruya_rls_bypass()
                OR EXISTS (
                    SELECT 1 FROM public.institution_users iu
                    WHERE iu.user_id = activity_log_legacy.user_id
                      AND iu.institution_id = public.ruya_rls_tenant_id()
                )
            );
    END IF;

    IF to_regclass('public.activity_log') IS NOT NULL THEN
        ALTER TABLE public.activity_log ENABLE ROW LEVEL SECURITY;
        ALTER TABLE public.activity_log FORCE ROW LEVEL SECURITY;
        DROP POLICY IF EXISTS ruya_activity_log_tenant ON public.activity_log;
        DROP POLICY IF EXISTS ruya_activity_log_insert ON public.activity_log;
        CREATE POLICY ruya_activity_log_tenant ON public.activity_log
            FOR SELECT
            USING (
                public.ruya_rls_bypass()
                OR EXISTS (
                    SELECT 1 FROM public.institution_users iu
                    WHERE iu.user_id = activity_log.user_id
                      AND iu.institution_id = public.ruya_rls_tenant_id()
                )
            );
        CREATE POLICY ruya_activity_log_insert ON public.activity_log
            FOR INSERT
            WITH CHECK (
                public.ruya_rls_bypass()
                OR user_id IS NULL
                OR EXISTS (
                    SELECT 1 FROM public.institution_users iu
                    WHERE iu.user_id = activity_log.user_id
                      AND iu.institution_id = public.ruya_rls_tenant_id()
                )
            );
    END IF;
END;
$ruya_rls_migration$;

SELECT 'Migration 038 complete: PostgreSQL tenant RLS policies enabled' AS status;
