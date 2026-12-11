-- =====================================================
-- 023_fulltext_search.sql
-- Full-text Search باستخدام PostgreSQL native capabilities
-- pg_trgm للـ fuzzy search + tsvector للـ FTS الكاملة
-- =====================================================

-- تفعيل الامتدادات (مطلوبة مرة واحدة فقط)
CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE EXTENSION IF NOT EXISTS unaccent;

-- ─── Courses: tsvector column ────────────────────────
-- يُدار تلقائياً بـ trigger عند INSERT/UPDATE
ALTER TABLE courses
    ADD COLUMN IF NOT EXISTS search_vector tsvector;

-- ملء القيم الموجودة
UPDATE courses
SET search_vector = to_tsvector('arabic',
    coalesce(title, '') || ' ' ||
    coalesce(description, '') || ' ' ||
    coalesce(category, '')
)
WHERE search_vector IS NULL;

-- GIN index للبحث الكامل (أسرع من GIST لـ tsvector)
CREATE INDEX IF NOT EXISTS idx_courses_search_vector
    ON courses USING GIN (search_vector);

-- Trigram index للـ LIKE/ILIKE queries
CREATE INDEX IF NOT EXISTS idx_courses_title_trgm
    ON courses USING GIN (title gin_trgm_ops);

-- Trigger: تحديث search_vector تلقائياً
CREATE OR REPLACE FUNCTION courses_search_vector_update()
RETURNS TRIGGER AS $$
BEGIN
    NEW.search_vector := to_tsvector('arabic',
        coalesce(NEW.title, '') || ' ' ||
        coalesce(NEW.description, '') || ' ' ||
        coalesce(NEW.category, '')
    );
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_courses_search_vector ON courses;
CREATE TRIGGER trg_courses_search_vector
    BEFORE INSERT OR UPDATE OF title, description, category
    ON courses
    FOR EACH ROW EXECUTE FUNCTION courses_search_vector_update();

-- ─── Users: تريغرام فقط (privacy — لا FTS على البيانات الشخصية) ───
CREATE INDEX IF NOT EXISTS idx_users_username_trgm
    ON users USING GIN (username gin_trgm_ops);

CREATE INDEX IF NOT EXISTS idx_users_email_trgm
    ON users USING GIN (email gin_trgm_ops);

-- ─── Search log (اختياري — لتحليل ما يبحث عنه المستخدمون) ──────
CREATE TABLE IF NOT EXISTS search_log (
    log_id      BIGSERIAL   PRIMARY KEY,
    user_id     INT         REFERENCES users(user_id) ON DELETE SET NULL,
    query       VARCHAR(255) NOT NULL,
    results_count INT       NOT NULL DEFAULT 0,
    searched_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_search_log_query_trgm
    ON search_log USING GIN (query gin_trgm_ops);
