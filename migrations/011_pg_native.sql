-- =====================================================
-- Phase 11: PostgreSQL Native Improvements
-- JSONB, GIN, trigram, full-text search, partial indexes
-- =====================================================

-- ══════════════════════════════════════════════════
-- 1. JSON → JSONB (better storage, indexing, operators)
-- ══════════════════════════════════════════════════

-- roles.permissions
ALTER TABLE roles
    ALTER COLUMN permissions TYPE JSONB
    USING permissions::JSONB;

-- users.custom_permissions
ALTER TABLE users
    ALTER COLUMN custom_permissions TYPE JSONB
    USING custom_permissions::JSONB;

-- institutions.settings_json
ALTER TABLE institutions
    ALTER COLUMN settings_json TYPE JSONB
    USING settings_json::JSONB;

-- courses.tags
ALTER TABLE courses
    ALTER COLUMN tags TYPE JSONB
    USING tags::JSONB;

-- quiz_questions.options_json
ALTER TABLE quiz_questions
    ALTER COLUMN options_json TYPE JSONB
    USING options_json::JSONB;

-- quiz_attempts.answers_json
ALTER TABLE quiz_attempts
    ALTER COLUMN answers_json TYPE JSONB
    USING answers_json::JSONB;

-- quiz_reports.report_json (migration 007)
ALTER TABLE quiz_reports
    ALTER COLUMN report_json TYPE JSONB
    USING report_json::JSONB;

-- security_events.details (migration 007)
ALTER TABLE security_events
    ALTER COLUMN details TYPE JSONB
    USING details::JSONB;

-- institution_subscriptions.features_json (migration 008)
ALTER TABLE institution_subscriptions
    ALTER COLUMN features_json TYPE JSONB
    USING features_json::JSONB;

-- users.metadata (migration 007)
ALTER TABLE users
    ALTER COLUMN metadata TYPE JSONB
    USING metadata::JSONB;

-- ══════════════════════════════════════════════════
-- 2. GIN Indexes on JSONB columns
-- يتيح البحث السريع داخل JSON بدون sequential scan
-- ══════════════════════════════════════════════════

CREATE INDEX IF NOT EXISTS gin_roles_permissions
    ON roles USING GIN (permissions);

CREATE INDEX IF NOT EXISTS gin_users_custom_permissions
    ON users USING GIN (custom_permissions)
    WHERE custom_permissions IS NOT NULL;

CREATE INDEX IF NOT EXISTS gin_courses_tags
    ON courses USING GIN (tags)
    WHERE tags IS NOT NULL;

CREATE INDEX IF NOT EXISTS gin_quiz_answers
    ON quiz_attempts USING GIN (answers_json)
    WHERE answers_json IS NOT NULL;

-- ══════════════════════════════════════════════════
-- 3. pg_trgm — Trigram indexes for LIKE/ILIKE search
-- يُحوّل LIKE '%search%' من sequential scan إلى index scan
-- ══════════════════════════════════════════════════

-- Extension already created in ruya_v3.sql header
-- CREATE EXTENSION IF NOT EXISTS pg_trgm;

-- courses full-text search (title + description)
CREATE INDEX IF NOT EXISTS trgm_courses_title
    ON courses USING GIN (title gin_trgm_ops)
    WHERE deleted_at IS NULL;

CREATE INDEX IF NOT EXISTS trgm_courses_description
    ON courses USING GIN (description gin_trgm_ops)
    WHERE deleted_at IS NULL;

-- users search (username + email)
CREATE INDEX IF NOT EXISTS trgm_users_username
    ON users USING GIN (username gin_trgm_ops);

CREATE INDEX IF NOT EXISTS trgm_users_email
    ON users USING GIN (email gin_trgm_ops);

-- institutions search
CREATE INDEX IF NOT EXISTS trgm_institutions_name
    ON institutions USING GIN (name gin_trgm_ops);

-- ══════════════════════════════════════════════════
-- 4. Full-Text Search (FTS) — Arabic + English
-- يُحوّل text search إلى tsvector للبحث الدلالي
-- ══════════════════════════════════════════════════

-- Add tsvector generated column to courses
ALTER TABLE courses
    ADD COLUMN IF NOT EXISTS fts_vector TSVECTOR
    GENERATED ALWAYS AS (
        setweight(to_tsvector('simple', COALESCE(title, '')),       'A') ||
        setweight(to_tsvector('simple', COALESCE(description, '')), 'B') ||
        setweight(to_tsvector('simple', COALESCE(category, '')),    'C')
    ) STORED;

CREATE INDEX IF NOT EXISTS idx_courses_fts
    ON courses USING GIN (fts_vector)
    WHERE deleted_at IS NULL;

-- Add tsvector generated column to users
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS fts_vector TSVECTOR
    GENERATED ALWAYS AS (
        setweight(to_tsvector('simple', COALESCE(username, '')), 'A') ||
        setweight(to_tsvector('simple', COALESCE(email,    '')), 'B') ||
        setweight(to_tsvector('simple', COALESCE(phone,    '')), 'C')
    ) STORED;

CREATE INDEX IF NOT EXISTS idx_users_fts
    ON users USING GIN (fts_vector);

-- ══════════════════════════════════════════════════
-- 5. Partial Indexes — للاستعلامات الشائعة
-- ══════════════════════════════════════════════════

-- الكورسات المنشورة والمتاحة (الأكثر استخداماً)
CREATE INDEX IF NOT EXISTS idx_courses_published_cat
    ON courses (category, created_at DESC)
    WHERE is_published = TRUE AND deleted_at IS NULL;

-- الإشعارات غير المقروءة (تظهر في كل صفحة)
CREATE INDEX IF NOT EXISTS idx_notif_unread_user
    ON notifications (user_id, created_at DESC)
    WHERE is_read = FALSE;

-- المحاولات الناجحة فقط
CREATE INDEX IF NOT EXISTS idx_qa_passed
    ON quiz_attempts (student_id, quiz_id)
    WHERE passed = TRUE;

-- المستخدمون النشطون فقط (معظم queries)
CREATE INDEX IF NOT EXISTS idx_users_active_role
    ON users (role_id, created_at DESC)
    WHERE is_active = TRUE AND deleted_at IS NULL;

-- الطلبات المعلقة (للوحة الإدارة)
CREATE INDEX IF NOT EXISTS idx_receipts_pending_inst
    ON payment_receipts (institution_id, created_at DESC)
    WHERE status = 'pending';

CREATE INDEX IF NOT EXISTS idx_requests_pending_inst
    ON student_requests (institution_id, created_at DESC)
    WHERE status = 'pending';

-- ══════════════════════════════════════════════════
-- 6. JSONB operators — permissions check helper
-- يسمح بـ: SELECT * FROM roles WHERE permissions @> '["read"]'
-- بدلاً من: SELECT * FROM roles WHERE permissions LIKE '%read%'
-- ══════════════════════════════════════════════════

-- لا يحتاج كود إضافي — GIN index على permissions يُفعّل @> تلقائياً
-- مثال PHP: $db->fetchOne("SELECT ... WHERE permissions @> ?::jsonb", 's', '["all"]')

-- ══════════════════════════════════════════════════
-- 7. Generated columns — grade_letter computed
-- ══════════════════════════════════════════════════
ALTER TABLE grades
    ADD COLUMN IF NOT EXISTS grade_letter_computed TEXT
    GENERATED ALWAYS AS (
        CASE
            WHEN max_score = 0 OR max_score IS NULL THEN NULL
            WHEN (score / max_score * 100) >= 90 THEN 'A+'
            WHEN (score / max_score * 100) >= 85 THEN 'A'
            WHEN (score / max_score * 100) >= 80 THEN 'A-'
            WHEN (score / max_score * 100) >= 75 THEN 'B+'
            WHEN (score / max_score * 100) >= 70 THEN 'B'
            WHEN (score / max_score * 100) >= 65 THEN 'C+'
            WHEN (score / max_score * 100) >= 60 THEN 'C'
            WHEN (score / max_score * 100) >= 50 THEN 'D'
            ELSE 'F'
        END
    ) STORED;

-- ══════════════════════════════════════════════════
-- 8. Row-Level Security (RLS) — اقتراح للمستقبل
-- يمنع الوصول إلى بيانات مؤسسة أخرى على مستوى DB
-- ══════════════════════════════════════════════════
-- ملاحظة: RLS يتطلب تغيير connection setup ليمرر current_user_id
-- مُعلَّق الآن — يُفعَّل في مرحلة multi-tenant لاحقة

-- ALTER TABLE courses       ENABLE ROW LEVEL SECURITY;
-- ALTER TABLE enrollments   ENABLE ROW LEVEL SECURITY;
-- ALTER TABLE grades        ENABLE ROW LEVEL SECURITY;
-- ALTER TABLE attendance    ENABLE ROW LEVEL SECURITY;
-- CREATE POLICY inst_isolation ON courses
--     USING (institution_id = current_setting('app.current_institution_id')::int);

SELECT 'Phase 11 PostgreSQL native improvements applied' AS status;
