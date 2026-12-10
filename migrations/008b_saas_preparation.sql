-- =====================================================
-- Phase 8: SaaS Preparation Migration
-- =====================================================

-- =============================================
-- 1. جدول الخطط (Plans)
-- =============================================
CREATE TABLE IF NOT EXISTS subscription_plans (
    plan_id         SERIAL NOT NULL,
    name            VARCHAR(50)      NOT NULL,
    slug            VARCHAR(30)      NOT NULL UNIQUE,
    price_monthly   DECIMAL(10,2)    NOT NULL DEFAULT FALSE,
    price_yearly    DECIMAL(10,2)    NOT NULL DEFAULT FALSE,
    max_students    INTEGER     NOT NULL DEFAULT 50,
    max_teachers    INTEGER     NOT NULL DEFAULT 5,
    max_courses     INTEGER     NOT NULL DEFAULT 10,
    max_storage_gb  DECIMAL(5,2)     NOT NULL DEFAULT 2,
    features_json   JSONB             NULL,
    is_active       BOOLEAN       NOT NULL DEFAULT TRUE,
    is_popular      BOOLEAN       NOT NULL DEFAULT FALSE,
    sort_order      SMALLINT NOT NULL DEFAULT FALSE,
    created_at      TIMESTAMP WITH TIME ZONE         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (plan_id)
);

-- بيانات افتراضية للخطط
INSERT INTO subscription_plans
    (name, slug, price_monthly, price_yearly, max_students, max_teachers, max_courses, max_storage_gb, features_json, is_popular, sort_order)
VALUES
    ('مجاني',    'free',       0,     0,     30,   2,   5,   1,   '["quizzes","announcements"]',         0, 1),
    ('أساسي',   'basic',      49,    470,   150,  10,  25,   5,   '["quizzes","announcements","reports","certificates"]', 0, 2),
    ('احترافي', 'pro',        149,   1430,  500,  30, 100,  20,   '["quizzes","announcements","reports","certificates","api","white_label","custom_domain"]', 1, 3),
    ('مؤسسي',   'enterprise', 399,   3830,  9999, 999, 9999, 100, '["all"]', 0, 4);

-- =============================================
-- 2. جدول اشتراكات المؤسسات (Subscriptions)
-- =============================================
CREATE TABLE IF NOT EXISTS institution_subscriptions (
    sub_id          SERIAL NOT NULL,
    institution_id  INT              NOT NULL,
    plan_id         INTEGER     NOT NULL,
    status TEXT CHECK (status IN ('trial','active','past_due','cancelled','expired')) NOT NULL DEFAULT 'trial',
    trial_ends_at   TIMESTAMP WITH TIME ZONE         NULL,
    current_period_start TIMESTAMP WITH TIME ZONE    NOT NULL,
    current_period_end   TIMESTAMP WITH TIME ZONE    NOT NULL,
    cancelled_at    TIMESTAMP WITH TIME ZONE         NULL,
    cancel_reason   VARCHAR(500)     NULL,
    created_at      TIMESTAMP WITH TIME ZONE         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP WITH TIME ZONE         NOT NULL DEFAULT NOW(), -- auto-updated by fn_set_updated_at trigger
    PRIMARY KEY (sub_id),
    UNIQUE (institution_id),
    CONSTRAINT fk_sub_institution FOREIGN KEY (institution_id) REFERENCES institutions(institution_id) ON DELETE CASCADE,
    CONSTRAINT fk_sub_plan        FOREIGN KEY (plan_id)        REFERENCES subscription_plans(plan_id)
);

-- =============================================
-- 3. جدول الفواتير (Invoices)
-- =============================================
CREATE TABLE IF NOT EXISTS invoices (
    invoice_id      SERIAL NOT NULL,
    institution_id  INT              NOT NULL,
    plan_id         INTEGER     NOT NULL,
    amount          DECIMAL(10,2)    NOT NULL,
    currency        CHAR(3)          NOT NULL DEFAULT 'USD',
    status TEXT CHECK (status IN ('draft','open','paid','void','uncollectible')) NOT NULL DEFAULT 'draft',
    period_start    TIMESTAMP WITH TIME ZONE         NOT NULL,
    period_end      TIMESTAMP WITH TIME ZONE         NOT NULL,
    paid_at         TIMESTAMP WITH TIME ZONE         NULL,
    invoice_number  VARCHAR(30)      NOT NULL,
    notes           TEXT             NULL,
    created_at      TIMESTAMP WITH TIME ZONE         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (invoice_id),
    UNIQUE (invoice_number),
    CONSTRAINT fk_inv_institution FOREIGN KEY (institution_id) REFERENCES institutions(institution_id) ON DELETE CASCADE,
    CONSTRAINT fk_inv_plan        FOREIGN KEY (plan_id)        REFERENCES subscription_plans(plan_id)
);

-- =============================================
-- 4. إعدادات White Label لكل مؤسسة
-- =============================================
CREATE TABLE IF NOT EXISTS institution_branding (
    branding_id     SERIAL NOT NULL,
    institution_id  INT              NOT NULL,
    logo_url        VARCHAR(500)     NULL,
    favicon_url     VARCHAR(500)     NULL,
    primary_color   CHAR(7)          NOT NULL DEFAULT '#4a6cf7',
    accent_color    CHAR(7)          NOT NULL DEFAULT '#f59e0b',
    font_family     VARCHAR(100)     NOT NULL DEFAULT 'Cairo',
    custom_domain   VARCHAR(200)     NULL UNIQUE,
    custom_css      TEXT             NULL,
    footer_text     VARCHAR(300)     NULL,
    support_email   VARCHAR(200)     NULL,
    updated_at      TIMESTAMP WITH TIME ZONE         NOT NULL DEFAULT NOW(), -- auto-updated by fn_set_updated_at trigger
    PRIMARY KEY (branding_id),
    UNIQUE (institution_id),
    CONSTRAINT fk_brand_institution FOREIGN KEY (institution_id) REFERENCES institutions(institution_id) ON DELETE CASCADE
);

-- =============================================
-- 5. إضافة tenant isolation columns لجداول موجودة
-- =============================================

-- تتبع الاستخدام الفعلي
CREATE TABLE IF NOT EXISTS institution_usage (
    usage_id        SERIAL NOT NULL,
    institution_id  INT              NOT NULL,
    month_year      CHAR(7)          NOT NULL,
    active_students INTEGER     NOT NULL DEFAULT FALSE,
    active_teachers INTEGER     NOT NULL DEFAULT FALSE,
    total_courses   INTEGER     NOT NULL DEFAULT FALSE,
    storage_used_mb INTEGER     NOT NULL DEFAULT FALSE,
    api_calls       INTEGER     NOT NULL DEFAULT FALSE,
    recorded_at     TIMESTAMP WITH TIME ZONE         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (usage_id),
    UNIQUE (institution_id, month_year),
    CONSTRAINT fk_usage_institution FOREIGN KEY (institution_id) REFERENCES institutions(institution_id) ON DELETE CASCADE
);

-- =============================================
-- 6. Trigger: تحديث usage تلقائياً عند تسجيل طالب
-- =============================================
-- Function for usage tracking trigger
CREATE OR REPLACE FUNCTION fn_update_usage_enroll()
RETURNS TRIGGER LANGUAGE plpgsql AS $$
DECLARE
    inst_id INTEGER;
BEGIN
    SELECT c.institution_id INTO inst_id
    FROM courses c WHERE c.course_id = NEW.course_id;
    IF inst_id IS NOT NULL THEN
        INSERT INTO institution_usage (institution_id, month_year, active_students)
        VALUES (inst_id, TO_CHAR(NOW(), 'YYYY-MM'), 1)
        ON CONFLICT (institution_id, month_year) DO UPDATE
            SET active_students = institution_usage.active_students + 1;
    END IF;
    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_update_usage_enroll ON enrollments;
CREATE TRIGGER trg_update_usage_enroll
    AFTER INSERT ON enrollments FOR EACH ROW
    EXECUTE FUNCTION fn_update_usage_enroll();

-- Auto-update updated_at for new SaaS tables
DROP TRIGGER IF EXISTS trg_sub_updated_at ON institution_subscriptions;
CREATE TRIGGER trg_sub_updated_at
    BEFORE UPDATE ON institution_subscriptions FOR EACH ROW
    EXECUTE FUNCTION fn_set_updated_at();

DROP TRIGGER IF EXISTS trg_branding_updated_at ON institution_branding;
CREATE TRIGGER trg_branding_updated_at
    BEFORE UPDATE ON institution_branding FOR EACH ROW
    EXECUTE FUNCTION fn_set_updated_at();

SELECT 'Phase 8 SaaS migration complete' AS status;
