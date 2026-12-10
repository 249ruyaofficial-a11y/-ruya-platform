-- =====================================================
-- Phase 5: Database Optimization Migration
-- PostgreSQL-native version
-- =====================================================

-- =============================================
-- 1. SOFT DELETE columns
-- =============================================
ALTER TABLE courses ADD COLUMN IF NOT EXISTS deleted_at TIMESTAMP WITH TIME ZONE NULL DEFAULT NULL;
ALTER TABLE lessons ADD COLUMN IF NOT EXISTS deleted_at TIMESTAMP WITH TIME ZONE NULL DEFAULT NULL;
ALTER TABLE users   ADD COLUMN IF NOT EXISTS deleted_at TIMESTAMP WITH TIME ZONE NULL DEFAULT NULL;

-- =============================================
-- 2. COUNTER CACHE columns on courses
-- =============================================
ALTER TABLE courses
    ADD COLUMN IF NOT EXISTS cached_lesson_count  SMALLINT NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS cached_enroll_count  INTEGER  NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS cached_avg_rating    DECIMAL(3,2) DEFAULT NULL;

-- =============================================
-- 3. INDEXES — PostgreSQL CREATE INDEX syntax
-- Prefixed with table name to avoid duplicates
-- =============================================

-- users
CREATE INDEX IF NOT EXISTS idx_users_role_active  ON users (role_id, is_active);
CREATE INDEX IF NOT EXISTS idx_users_last_login   ON users (last_login);
CREATE INDEX IF NOT EXISTS idx_users_created_at   ON users (created_at);
CREATE INDEX IF NOT EXISTS idx_users_deleted_at   ON users (deleted_at) WHERE deleted_at IS NOT NULL;

-- courses
CREATE INDEX IF NOT EXISTS idx_courses_instructor_pub  ON courses (instructor_id, is_published);
CREATE INDEX IF NOT EXISTS idx_courses_institution_pub ON courses (institution_id, is_published);
CREATE INDEX IF NOT EXISTS idx_courses_category        ON courses (category);
CREATE INDEX IF NOT EXISTS idx_courses_featured        ON courses (is_featured) WHERE is_featured = TRUE;
CREATE INDEX IF NOT EXISTS idx_courses_created_at      ON courses (created_at);
CREATE INDEX IF NOT EXISTS idx_courses_deleted_at      ON courses (deleted_at) WHERE deleted_at IS NOT NULL;

-- lessons
CREATE INDEX IF NOT EXISTS idx_lessons_course_sort  ON lessons (course_id, sort_order);
CREATE INDEX IF NOT EXISTS idx_lessons_section_sort ON lessons (section_id, sort_order);
CREATE INDEX IF NOT EXISTS idx_lessons_deleted_at   ON lessons (deleted_at) WHERE deleted_at IS NOT NULL;

-- enrollments
CREATE INDEX IF NOT EXISTS idx_enrollments_student    ON enrollments (student_id);
CREATE INDEX IF NOT EXISTS idx_enrollments_course     ON enrollments (course_id);
CREATE INDEX IF NOT EXISTS idx_enrollments_enrolled_at ON enrollments (enrolled_at);
CREATE INDEX IF NOT EXISTS idx_enrollments_payment    ON enrollments (payment_status);

-- lesson_progress
CREATE INDEX IF NOT EXISTS idx_lp_student_done ON lesson_progress (student_id, completed);
CREATE INDEX IF NOT EXISTS idx_lp_lesson       ON lesson_progress (lesson_id);

-- grades
CREATE INDEX IF NOT EXISTS idx_grades_student_course ON grades (student_id, course_id);
CREATE INDEX IF NOT EXISTS idx_grades_teacher        ON grades (teacher_id);
CREATE INDEX IF NOT EXISTS idx_grades_type           ON grades (grade_type);

-- attendance
CREATE INDEX IF NOT EXISTS idx_att_student_date ON attendance (student_id, date);
CREATE INDEX IF NOT EXISTS idx_att_course_date  ON attendance (course_id, date);
CREATE INDEX IF NOT EXISTS idx_att_teacher      ON attendance (teacher_id);

-- notifications
CREATE INDEX IF NOT EXISTS idx_notif_user_read  ON notifications (user_id, is_read);
CREATE INDEX IF NOT EXISTS idx_notif_created_at ON notifications (created_at);

-- announcements
CREATE INDEX IF NOT EXISTS idx_ann_pinned      ON announcements (is_pinned, created_at);
CREATE INDEX IF NOT EXISTS idx_ann_institution ON announcements (institution_id);

-- payment_receipts
CREATE INDEX IF NOT EXISTS idx_pr_status      ON payment_receipts (status);
CREATE INDEX IF NOT EXISTS idx_pr_student     ON payment_receipts (student_id);
CREATE INDEX IF NOT EXISTS idx_pr_institution ON payment_receipts (institution_id);

-- student_requests
CREATE INDEX IF NOT EXISTS idx_sr_status  ON student_requests (status);
CREATE INDEX IF NOT EXISTS idx_sr_student ON student_requests (student_id);
CREATE INDEX IF NOT EXISTS idx_sr_type    ON student_requests (type);

-- quiz_attempts
CREATE INDEX IF NOT EXISTS idx_qa_student_quiz  ON quiz_attempts (student_id, quiz_id);
CREATE INDEX IF NOT EXISTS idx_qa_submitted_at  ON quiz_attempts (attempted_at);

-- activity_log
CREATE INDEX IF NOT EXISTS idx_al_user_time  ON activity_log (user_id, created_at);
CREATE INDEX IF NOT EXISTS idx_al_action     ON activity_log (action);
CREATE INDEX IF NOT EXISTS idx_al_created_at ON activity_log (created_at);

-- institution_users
CREATE INDEX IF NOT EXISTS idx_iu_user      ON institution_users (user_id);
CREATE INDEX IF NOT EXISTS idx_iu_inst_role ON institution_users (institution_id, role_in_inst);

-- =============================================
-- 4. TRIGGERS — PostgreSQL syntax (requires function)
-- =============================================

-- Function: increment/decrement cached_lesson_count
CREATE OR REPLACE FUNCTION fn_update_lesson_count()
RETURNS TRIGGER LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        UPDATE courses SET cached_lesson_count = cached_lesson_count + 1
        WHERE course_id = NEW.course_id;
    ELSIF TG_OP = 'DELETE' THEN
        UPDATE courses SET cached_lesson_count = GREATEST(0, cached_lesson_count - 1)
        WHERE course_id = OLD.course_id;
    END IF;
    RETURN NULL;
END;
$$;

DROP TRIGGER IF EXISTS trg_lesson_insert ON lessons;
CREATE TRIGGER trg_lesson_insert
    AFTER INSERT ON lessons FOR EACH ROW
    EXECUTE FUNCTION fn_update_lesson_count();

DROP TRIGGER IF EXISTS trg_lesson_delete ON lessons;
CREATE TRIGGER trg_lesson_delete
    AFTER DELETE ON lessons FOR EACH ROW
    EXECUTE FUNCTION fn_update_lesson_count();

-- Function: increment/decrement cached_enroll_count
CREATE OR REPLACE FUNCTION fn_update_enroll_count()
RETURNS TRIGGER LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        UPDATE courses SET cached_enroll_count = cached_enroll_count + 1
        WHERE course_id = NEW.course_id;
    ELSIF TG_OP = 'DELETE' THEN
        UPDATE courses SET cached_enroll_count = GREATEST(0, cached_enroll_count - 1)
        WHERE course_id = OLD.course_id;
    END IF;
    RETURN NULL;
END;
$$;

DROP TRIGGER IF EXISTS trg_enroll_insert ON enrollments;
CREATE TRIGGER trg_enroll_insert
    AFTER INSERT ON enrollments FOR EACH ROW
    EXECUTE FUNCTION fn_update_enroll_count();

DROP TRIGGER IF EXISTS trg_enroll_delete ON enrollments;
CREATE TRIGGER trg_enroll_delete
    AFTER DELETE ON enrollments FOR EACH ROW
    EXECUTE FUNCTION fn_update_enroll_count();

-- =============================================
-- 5. updated_at AUTO-UPDATE TRIGGER
-- (بديل ON UPDATE CURRENT_TIMESTAMP في MySQL)
-- =============================================
CREATE OR REPLACE FUNCTION fn_set_updated_at()
RETURNS TRIGGER LANGUAGE plpgsql AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_users_updated_at   ON users;
CREATE TRIGGER trg_users_updated_at
    BEFORE UPDATE ON users FOR EACH ROW
    EXECUTE FUNCTION fn_set_updated_at();

DROP TRIGGER IF EXISTS trg_courses_updated_at ON courses;
CREATE TRIGGER trg_courses_updated_at
    BEFORE UPDATE ON courses FOR EACH ROW
    EXECUTE FUNCTION fn_set_updated_at();


DROP TRIGGER IF EXISTS trg_institutions_updated_at ON institutions;
CREATE TRIGGER trg_institutions_updated_at
    BEFORE UPDATE ON institutions FOR EACH ROW
    EXECUTE FUNCTION fn_set_updated_at();
-- =============================================
-- 6. SYNC initial counter values
-- =============================================
UPDATE courses c SET
    cached_lesson_count = (SELECT COUNT(*) FROM lessons l WHERE l.course_id = c.course_id),
    cached_enroll_count = (SELECT COUNT(*) FROM enrollments e WHERE e.course_id = c.course_id);

-- =============================================
-- 7. CLEANUP — expired records
-- =============================================
DELETE FROM api_tokens WHERE expires_at < NOW();
DELETE FROM login_attempts
    WHERE locked_until IS NULL
    AND last_attempt < NOW() - INTERVAL '1 hour';

-- =============================================
-- 8. PostgreSQL-native: dashboard stats VIEW
-- (بديل Stored Procedure — لا تحتاج DELIMITER)
-- =============================================
CREATE OR REPLACE VIEW v_dashboard_stats AS
SELECT
    (SELECT COUNT(*) FROM users       WHERE is_active = TRUE AND deleted_at IS NULL) AS total_users,
    (SELECT COUNT(*) FROM users       WHERE role_id = 6 AND is_active = TRUE)        AS students,
    (SELECT COUNT(*) FROM users       WHERE role_id = 4 AND is_active = TRUE)        AS teachers,
    (SELECT COUNT(*) FROM institutions WHERE is_active = TRUE)                        AS institutions,
    (SELECT COUNT(*) FROM courses     WHERE deleted_at IS NULL)                       AS courses,
    (SELECT COUNT(*) FROM courses     WHERE is_published = TRUE AND deleted_at IS NULL) AS published_courses,
    (SELECT COUNT(*) FROM enrollments)                                                AS enrollments,
    (SELECT COUNT(*) FROM payment_receipts WHERE status = 'pending')                  AS pending_receipts,
    (SELECT COUNT(*) FROM student_requests  WHERE status = 'pending')                 AS pending_requests;

SELECT 'Phase 5 optimization complete' AS status;
