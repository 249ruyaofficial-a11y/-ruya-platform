-- =====================================================
-- 022_feature_flags.sql
-- Subscription feature flags لكل plan
-- يفصل الـ plan (اسم) عن الـ features (ما يُسمح به)
-- =====================================================

-- جدول تعريف الـ features المتاحة في المنصة
CREATE TABLE IF NOT EXISTS platform_features (
    feature_key     VARCHAR(80)  PRIMARY KEY,
    label_ar        VARCHAR(120) NOT NULL,
    description_ar  TEXT,
    is_active       BOOLEAN      NOT NULL DEFAULT TRUE
);

-- جدول ربط الـ features بالـ plans
CREATE TABLE IF NOT EXISTS plan_features (
    plan_name       VARCHAR(50) NOT NULL,
    feature_key     VARCHAR(80) NOT NULL REFERENCES platform_features(feature_key) ON DELETE CASCADE,
    limit_value     INT         DEFAULT NULL, -- NULL = unlimited
    created_at      TIMESTAMPTZ DEFAULT NOW(),
    PRIMARY KEY (plan_name, feature_key)
);

-- جدول تتبع الـ grace period بعد انتهاء الاشتراك
CREATE TABLE IF NOT EXISTS subscription_grace_periods (
    institution_id  INT         PRIMARY KEY REFERENCES institutions(institution_id) ON DELETE CASCADE,
    expires_at      TIMESTAMPTZ NOT NULL,     -- وقت انتهاء الاشتراك الأصلي
    grace_ends_at   TIMESTAMPTZ NOT NULL,     -- بعد 7 أيام = آخر موعد قبل تجميد الحساب
    notified_at     TIMESTAMPTZ,              -- متى أُرسل إشعار التحذير
    created_at      TIMESTAMPTZ DEFAULT NOW()
);

-- جدول webhook events للدفع
CREATE TABLE IF NOT EXISTS payment_webhook_events (
    event_id        BIGSERIAL   PRIMARY KEY,
    provider        VARCHAR(30) NOT NULL, -- 'stripe' | 'paypal'
    event_type      VARCHAR(80) NOT NULL, -- 'invoice.paid' | 'customer.subscription.deleted' ...
    payload         JSONB       NOT NULL,
    signature_valid BOOLEAN     NOT NULL DEFAULT FALSE,
    processed       BOOLEAN     NOT NULL DEFAULT FALSE,
    processed_at    TIMESTAMPTZ,
    error_msg       TEXT,
    created_at      TIMESTAMPTZ DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_webhook_events_processed
    ON payment_webhook_events (processed, created_at DESC);

-- Seed: الـ features الأساسية
INSERT INTO platform_features (feature_key, label_ar) VALUES
    ('courses.create',         'إنشاء الكورسات'),
    ('courses.max',            'الحد الأقصى للكورسات'),
    ('students.max',           'الحد الأقصى للطلاب'),
    ('exams.enabled',          'نظام الاختبارات'),
    ('reports.advanced',       'التقارير المتقدمة'),
    ('api.access',             'وصول API الخارجي'),
    ('storage.gb',             'مساحة التخزين (GB)'),
    ('custom.branding',        'الهوية المؤسسية المخصصة'),
    ('support.priority',       'الدعم الفني المميز'),
    ('multi.branch',           'دعم الفروع المتعددة')
ON CONFLICT DO NOTHING;

-- Seed: features لكل plan
INSERT INTO plan_features (plan_name, feature_key, limit_value) VALUES
-- Basic
('basic', 'courses.create',   1),
('basic', 'courses.max',      10),
('basic', 'students.max',     100),
('basic', 'exams.enabled',    1),
('basic', 'storage.gb',       5),
-- Pro
('pro',   'courses.create',   1),
('pro',   'courses.max',      100),
('pro',   'students.max',     1000),
('pro',   'exams.enabled',    1),
('pro',   'reports.advanced', 1),
('pro',   'api.access',       1),
('pro',   'storage.gb',       50),
-- Enterprise
('enterprise', 'courses.create',    1),
('enterprise', 'courses.max',       NULL),
('enterprise', 'students.max',      NULL),
('enterprise', 'exams.enabled',     1),
('enterprise', 'reports.advanced',  1),
('enterprise', 'api.access',        1),
('enterprise', 'storage.gb',        NULL),
('enterprise', 'custom.branding',   1),
('enterprise', 'support.priority',  1),
('enterprise', 'multi.branch',      1)
ON CONFLICT DO NOTHING;
