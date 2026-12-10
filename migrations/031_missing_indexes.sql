-- =====================================================
-- migrations/031_missing_indexes.sql
-- v16 Medium Fix: فهارس أداء مفقودة
-- =====================================================

-- Partial index للـ soft-delete (أسرع بكثير من full scan)
CREATE INDEX IF NOT EXISTS idx_quizzes_active
    ON quizzes (course_id, is_published)
    WHERE deleted_at IS NULL;

-- فهرس tenant+student للـ grades
CREATE INDEX IF NOT EXISTS idx_grades_inst_student
    ON grades (institution_id, student_id)
    WHERE institution_id IS NOT NULL;

-- فهرس tenant للـ enrollments
CREATE INDEX IF NOT EXISTS idx_enrollments_inst_student
    ON enrollments (institution_id, student_id)
    WHERE institution_id IS NOT NULL;

-- فهرس لـ must_change_password (نادراً لكن مفيد للـ admin queries)
CREATE INDEX IF NOT EXISTS idx_users_must_change
    ON users (must_change_password)
    WHERE must_change_password = TRUE;

-- فهرس لـ quiz_attempts لتسريع countAttempts()
CREATE INDEX IF NOT EXISTS idx_qa_student_quiz_passed
    ON quiz_attempts (student_id, quiz_id, passed);

-- فهرس لـ notifications غير المقروءة (unreadCount query سريع)
CREATE INDEX IF NOT EXISTS idx_notif_user_unread
    ON notifications (user_id, is_read)
    WHERE is_read = FALSE;

-- فهرس لـ activity_log بالتاريخ (للتقارير والـ cleanup)
CREATE INDEX IF NOT EXISTS idx_activity_log_date
    ON activity_log (created_at DESC);

SELECT '031 missing indexes applied' AS status;
