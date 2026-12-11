-- =====================================================
-- migration 029: search_log table
-- الجدول كان مستخدماً في api/v1/search.php لكنه
-- لم يكن موجوداً في أي migration سابق → يُسبب SQL error
-- =====================================================

CREATE TABLE IF NOT EXISTS search_log (
    id            BIGSERIAL PRIMARY KEY,
    user_id       INT          REFERENCES users(user_id) ON DELETE SET NULL,
    query         TEXT         NOT NULL,
    query_type    VARCHAR(20)  NOT NULL DEFAULT 'all',   -- 'all' | 'courses' | 'users'
    results_count INT          NOT NULL DEFAULT 0,
    response_ms   INT,                                   -- وقت الاستجابة بالـ ms (اختياري)
    ip_address    INET,
    created_at    TIMESTAMPTZ  NOT NULL DEFAULT NOW()
);

-- The table may pre-exist in installations with an older/incomplete schema.
-- CREATE TABLE IF NOT EXISTS does not add columns to an existing table.
ALTER TABLE search_log
    ADD COLUMN IF NOT EXISTS created_at TIMESTAMPTZ NOT NULL DEFAULT NOW();

-- فهارس للتحليل والـ analytics
CREATE INDEX IF NOT EXISTS idx_search_log_created  ON search_log (created_at DESC);
CREATE INDEX IF NOT EXISTS idx_search_log_user     ON search_log (user_id)
    WHERE user_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_search_log_query    ON search_log USING gin (to_tsvector('simple', query));

-- تنظيف تلقائي — احتفظ بآخر 90 يوم فقط (لا تتراكم البيانات)
-- يُشغَّل بواسطة cron job (config/crontab)
COMMENT ON TABLE search_log IS
    'سجل عمليات البحث — يُنظَّف تلقائياً بعد 90 يوم عبر migration 016 cleanup job';

-- Row-level Security: فقط owner/admin يقرأ search_log
-- (يُفعَّل لاحقاً عند تفعيل RLS على PostgreSQL)
-- ALTER TABLE search_log ENABLE ROW LEVEL SECURITY;
