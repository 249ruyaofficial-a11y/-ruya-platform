-- =====================================================
-- migrations/030_tenant_isolation_columns.sql
-- v16 CRITICAL FIX: إضافة institution_id لجداول
-- quizzes, grades, enrollments
-- يُصحح CRITICAL-002: ExamModel/GradeModel/EnrollmentModel
-- tenanted=true لكن الجداول لم تكن تملك institution_id
-- =====================================================

-- 1. quizzes
ALTER TABLE quizzes
    ADD COLUMN IF NOT EXISTS institution_id INT
    REFERENCES institutions(institution_id) ON DELETE SET NULL;

-- تعبئة من courses
UPDATE quizzes q
SET institution_id = c.institution_id
FROM courses c
WHERE q.course_id = c.course_id
  AND q.institution_id IS NULL;

CREATE INDEX IF NOT EXISTS idx_quizzes_institution
    ON quizzes (institution_id)
    WHERE institution_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_quizzes_inst_published
    ON quizzes (institution_id, is_published)
    WHERE deleted_at IS NULL;

-- 2. grades
ALTER TABLE grades
    ADD COLUMN IF NOT EXISTS institution_id INT
    REFERENCES institutions(institution_id) ON DELETE SET NULL;

UPDATE grades g
SET institution_id = c.institution_id
FROM courses c
WHERE g.course_id = c.course_id
  AND g.institution_id IS NULL;

CREATE INDEX IF NOT EXISTS idx_grades_institution
    ON grades (institution_id)
    WHERE institution_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_grades_inst_student
    ON grades (institution_id, student_id);

-- 3. enrollments
ALTER TABLE enrollments
    ADD COLUMN IF NOT EXISTS institution_id INT
    REFERENCES institutions(institution_id) ON DELETE SET NULL;

UPDATE enrollments e
SET institution_id = c.institution_id
FROM courses c
WHERE e.course_id = c.course_id
  AND e.institution_id IS NULL;

CREATE INDEX IF NOT EXISTS idx_enrollments_institution
    ON enrollments (institution_id)
    WHERE institution_id IS NOT NULL;

-- 4. must_change_password (للكلمات المرور المؤقتة)
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS must_change_password BOOLEAN NOT NULL DEFAULT FALSE;

SELECT 'Migration 030 complete: tenant columns added to quizzes/grades/enrollments' AS status;
