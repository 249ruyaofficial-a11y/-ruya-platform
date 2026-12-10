-- =====================================================
-- Migration 006: فهارس مفقودة + تحسينات إضافية
-- =====================================================
-- login_attempts — يُستعلم كثيراً بـ attempt_key
ALTER TABLE login_attempts

-- quiz_questions — يُجلب دائماً بـ quiz_id
ALTER TABLE quiz_questions

-- quiz_attempts — يُجلب بـ student+quiz لفحص عدد المحاولات
ALTER TABLE quiz_attempts

-- grades — فلترة بـ student+course متكررة
ALTER TABLE grades

-- notifications — حذف الإشعارات القديمة (cleanup)
ALTER TABLE notifications

-- activity_log — partitioning جاهز بـ created_at
-- (الـ partition نفسه يحتاج موافقة منفصلة)
ALTER TABLE activity_log

SELECT 'Migration 006 complete' AS status;

CREATE INDEX IF NOT EXISTS idx_key_locked ON login_attempts (attempt_key, locked_until);
CREATE INDEX IF NOT EXISTS idx_quiz_sort ON quiz_questions (quiz_id, sort_order);
CREATE INDEX IF NOT EXISTS idx_student_quiz ON quiz_attempts (student_id, quiz_id);
CREATE INDEX IF NOT EXISTS idx_student_course_type ON grades (student_id, course_id, grade_type);
CREATE INDEX IF NOT EXISTS idx_created_read ON notifications (created_at, is_read);
CREATE INDEX IF NOT EXISTS idx_entity ON activity_log (entity_type, entity_id);
-- =====================================================
-- PostgreSQL Native Improvements (Phase 7 additions)
-- =====================================================

-- 1. تحويل permissions JSONB → JSONB (better indexing)
ALTER TABLE roles ALTER COLUMN permissions TYPE JSONB USING permissions::JSONB;

-- 2. GIN index على permissions JSONB للبحث السريع
CREATE INDEX IF NOT EXISTS idx_roles_permissions_gin ON roles USING GIN (permissions);

-- 3. Partial indexes لتحسين الأداء في أكثر queries شيوعاً
CREATE INDEX IF NOT EXISTS idx_courses_active_pub
    ON courses (institution_id, instructor_id)
    WHERE is_published = TRUE AND deleted_at IS NULL;

CREATE INDEX IF NOT EXISTS idx_users_active_students
    ON users (created_at)
    WHERE role_id = 6 AND is_active = TRUE AND deleted_at IS NULL;

CREATE INDEX IF NOT EXISTS idx_notif_unread
    ON notifications (user_id, created_at)
    WHERE is_read = FALSE;

CREATE INDEX IF NOT EXISTS idx_attendance_present
    ON attendance (course_id, date)
    WHERE status = 'present';

-- 4. Trigram index لدعم البحث النصي (LIKE '%...%') على users
CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE INDEX IF NOT EXISTS idx_users_username_trgm
    ON users USING GIN (username gin_trgm_ops);
CREATE INDEX IF NOT EXISTS idx_courses_title_trgm
    ON courses USING GIN (title gin_trgm_ops);

-- 5. Composite index للـ attendance report الأكثر استخداماً
CREATE INDEX IF NOT EXISTS idx_att_composite
    ON attendance (student_id, course_id, date DESC);

-- 6. Index على updated_at للـ sync queries في الـ API
CREATE INDEX IF NOT EXISTS idx_courses_updated_at ON courses (updated_at DESC);
CREATE INDEX IF NOT EXISTS idx_lessons_updated_at ON lessons (updated_at) WHERE updated_at IS NOT NULL;

SELECT 'Phase 7 native improvements applied' AS status;
