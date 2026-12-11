-- RUYA-MIGRATION: MANUAL-REVIEW
-- =====================================================
-- Migration 008: Database Security & Integrity
-- اقتراح للمراجعة — لا تنفذ قبل الاختبار
-- =====================================================

-- ملاحظة: ENGINE=InnoDB لا معنى له في PostgreSQL — محذوف
-- =====================================================
-- 2. إضافة ON DELETE لـ FK الناقصة
-- =====================================================

-- users.role_id — حالياً بدون ON DELETE (يمنع حذف role إذا كان مستخدم يستخدمه)
-- هذا سلوك صحيح — نضيف RESTRICT صراحةً
ALTER TABLE users
    DROP CONSTRAINT IF EXISTS users_ibfk_1,
    ADD CONSTRAINT fk_users_role
        FOREIGN KEY (role_id) REFERENCES roles(role_id) ON DELETE RESTRICT ON UPDATE CASCADE;

-- =====================================================
-- 3. إضافة soft delete لـ users (بدل CASCADE القاسي)
-- =====================================================
-- المشكلة: حذف user يحذف enrollments, grades, attendance كلها بـ CASCADE
-- الحل المقترح: soft delete بدلاً من حذف فعلي

-- خطوة 1: إضافة عمود deleted_at
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS deleted_at TIMESTAMP WITH TIME ZONE NULL DEFAULT NULL;

-- خطوة 2: index للتصفية السريعة
CREATE INDEX IF NOT EXISTS idx_users_active_deleted ON users (is_active, deleted_at) WHERE deleted_at IS NOT NULL;

-- =====================================================
-- 4. منع orphan records في cached counts
-- =====================================================
-- إضافة Trigger لتحديث cached_enroll_count تلقائياً
-- (بديل أكثر موثوقية من التحديث اليدوي في PHP)

-- Triggers مُعرَّفة في 005_db_optimization.sql (fn_update_lesson_count, fn_update_enroll_count)
-- إعادة تعريفها هنا للأمان:
DROP TRIGGER IF EXISTS trg_enroll_insert ON enrollments;
CREATE TRIGGER trg_enroll_insert
    AFTER INSERT ON enrollments FOR EACH ROW
    EXECUTE FUNCTION fn_update_enroll_count();

DROP TRIGGER IF EXISTS trg_enroll_delete ON enrollments;
CREATE TRIGGER trg_enroll_delete
    AFTER DELETE ON enrollments FOR EACH ROW
    EXECUTE FUNCTION fn_update_enroll_count();

DROP TRIGGER IF EXISTS trg_lesson_insert ON lessons;
CREATE TRIGGER trg_lesson_insert
    AFTER INSERT ON lessons FOR EACH ROW
    EXECUTE FUNCTION fn_update_lesson_count();

DROP TRIGGER IF EXISTS trg_lesson_delete ON lessons;
CREATE TRIGGER trg_lesson_delete
    AFTER DELETE ON lessons FOR EACH ROW
    EXECUTE FUNCTION fn_update_lesson_count();

-- =====================================================
-- 5. إعادة مزامنة cached counts (تصحيح البيانات الحالية)
-- =====================================================

UPDATE courses c
SET cached_enroll_count = (
    SELECT COUNT(*) FROM enrollments WHERE course_id = c.course_id
),
cached_lesson_count = (
    SELECT COUNT(*) FROM lessons WHERE course_id = c.course_id AND deleted_at IS NULL
);

-- =====================================================
-- 6. orphan records cleanup (اقتراح — راجع قبل التنفيذ)
-- =====================================================

-- فحص orphans (لا تحذف — فقط فحص)
SELECT 'grades بدون course' AS issue, COUNT(*) AS count
FROM grades g LEFT JOIN courses c ON g.course_id=c.course_id
WHERE c.course_id IS NULL;

SELECT 'attendance بدون course' AS issue, COUNT(*) AS count
FROM attendance a LEFT JOIN courses c ON a.course_id=c.course_id
WHERE c.course_id IS NULL;

SELECT 'lesson_progress بدون lesson' AS issue, COUNT(*) AS count
FROM lesson_progress lp LEFT JOIN lessons l ON lp.lesson_id=l.lesson_id
WHERE l.lesson_id IS NULL;

-- =====================================================
-- التأثيرات والمخاطر
-- =====================================================
-- ALTER ENGINE: آمن — لا يتغير البيانات
-- ALTER users (deleted_at): آمن — ADD COLUMN nullable
-- Triggers: يؤثر على INSERT/DELETE في enrollments/lessons — اختبر أولاً
-- UPDATE cached counts: يُصحح البيانات — آمن إذا كانت triggers ستُدار لاحقاً

SELECT 'Migration 008 preview complete — awaiting approval' AS status;

-- idx_users_active_deleted مُعرَّف أعلاه