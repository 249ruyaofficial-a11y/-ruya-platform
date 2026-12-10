-- =====================================================
-- 034_teacher_notes_tenant_scope.sql
-- Add tenant ownership to teacher notes so the same teacher account
-- cannot read notes created in another institution.
-- =====================================================

ALTER TABLE teacher_notes
    ADD COLUMN IF NOT EXISTS institution_id INT
    REFERENCES institutions(institution_id) ON DELETE SET NULL;

-- Backfill notes with an explicit course first.
UPDATE teacher_notes tn
SET institution_id = c.institution_id
FROM courses c
WHERE tn.course_id = c.course_id
  AND tn.institution_id IS NULL
  AND c.institution_id IS NOT NULL;

-- Legacy notes without course_id are backfilled only when teacher and
-- student share exactly one institution. Ambiguous rows remain NULL and
-- are intentionally hidden from tenant-scoped reads pending manual review.
WITH shared_membership AS (
    SELECT tn.note_id,
           MIN(ti.institution_id) AS institution_id,
           COUNT(DISTINCT ti.institution_id) AS institution_count
    FROM teacher_notes tn
    JOIN institution_users ti
      ON ti.user_id = tn.teacher_id AND ti.role_in_inst = 'teacher'
    JOIN institution_users si
      ON si.user_id = tn.student_id
     AND si.institution_id = ti.institution_id
     AND si.role_in_inst = 'student'
    WHERE tn.institution_id IS NULL
    GROUP BY tn.note_id
    HAVING COUNT(DISTINCT ti.institution_id) = 1
)
UPDATE teacher_notes tn
SET institution_id = sm.institution_id
FROM shared_membership sm
WHERE sm.note_id = tn.note_id;

CREATE INDEX IF NOT EXISTS idx_teacher_notes_tenant_teacher
    ON teacher_notes (institution_id, teacher_id, created_at DESC);

SELECT 'Migration 034 complete: teacher_notes tenant scope added' AS status;
