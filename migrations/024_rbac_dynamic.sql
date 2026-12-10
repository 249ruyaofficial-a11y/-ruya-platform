-- =====================================================
-- 024_rbac_dynamic.sql — Dynamic RBAC System
-- يُضاف فوق النظام القائم بدون كسره
-- =====================================================

-- ── 1. جدول الصلاحيات ─────────────────────────────
CREATE TABLE IF NOT EXISTS permissions (
    permission_id   SERIAL      PRIMARY KEY,
    key             VARCHAR(100) NOT NULL UNIQUE,  -- 'courses.create'
    label_ar        VARCHAR(150) NOT NULL,
    category        VARCHAR(60)  NOT NULL DEFAULT 'general',
    created_at      TIMESTAMPTZ  DEFAULT NOW()
);

-- ── 2. جدول الأدوار الديناميكية ───────────────────
-- يعمل جانباً مع جدول roles الموجود
CREATE TABLE IF NOT EXISTS rbac_roles (
    rbac_role_id    SERIAL      PRIMARY KEY,
    name            VARCHAR(80)  NOT NULL UNIQUE,   -- 'super_admin', 'content_manager'
    label_ar        VARCHAR(120) NOT NULL,
    parent_role_id  INT          REFERENCES rbac_roles(rbac_role_id) ON DELETE SET NULL,
    is_system       BOOLEAN      NOT NULL DEFAULT FALSE, -- أدوار النظام لا تُحذف
    created_at      TIMESTAMPTZ  DEFAULT NOW()
);

-- ── 3. ربط الأدوار بالصلاحيات ─────────────────────
CREATE TABLE IF NOT EXISTS role_permissions (
    rbac_role_id    INT NOT NULL REFERENCES rbac_roles(rbac_role_id)   ON DELETE CASCADE,
    permission_id   INT NOT NULL REFERENCES permissions(permission_id) ON DELETE CASCADE,
    granted_at      TIMESTAMPTZ DEFAULT NOW(),
    granted_by      INT REFERENCES users(user_id) ON DELETE SET NULL,
    PRIMARY KEY (rbac_role_id, permission_id)
);

-- ── 4. ربط المستخدمين بالأدوار الديناميكية ────────
CREATE TABLE IF NOT EXISTS user_rbac_roles (
    user_id         INT NOT NULL REFERENCES users(user_id)         ON DELETE CASCADE,
    rbac_role_id    INT NOT NULL REFERENCES rbac_roles(rbac_role_id) ON DELETE CASCADE,
    assigned_at     TIMESTAMPTZ DEFAULT NOW(),
    assigned_by     INT REFERENCES users(user_id) ON DELETE SET NULL,
    expires_at      TIMESTAMPTZ,                   -- NULL = لا تنتهي
    PRIMARY KEY (user_id, rbac_role_id)
);

-- ── Indexes ────────────────────────────────────────
CREATE INDEX IF NOT EXISTS idx_role_permissions_role
    ON role_permissions (rbac_role_id);
CREATE INDEX IF NOT EXISTS idx_user_rbac_roles_user
    ON user_rbac_roles (user_id);
CREATE INDEX IF NOT EXISTS idx_permissions_key
    ON permissions (key);

-- ── 5. Seed: الصلاحيات الكاملة ──────────────────
INSERT INTO permissions (key, label_ar, category) VALUES
-- System
('system.settings',         'إعدادات النظام',           'system'),
('system.logs',             'سجلات النظام',              'system'),
('system.roles',            'إدارة الأدوار',             'system'),
-- Users
('users.view',              'عرض المستخدمين',            'users'),
('users.create',            'إنشاء مستخدم',              'users'),
('users.edit',              'تعديل مستخدم',              'users'),
('users.delete',            'حذف مستخدم',                'users'),
('users.toggle_active',     'تفعيل/تعطيل مستخدم',       'users'),
('users.change_role',       'تغيير دور مستخدم',          'users'),
-- Institutions
('institutions.view',       'عرض المؤسسات',              'institutions'),
('institutions.create',     'إنشاء مؤسسة',               'institutions'),
('institutions.edit',       'تعديل مؤسسة',               'institutions'),
('institutions.delete',     'حذف مؤسسة',                 'institutions'),
-- Courses
('courses.view',            'عرض الكورسات',              'courses'),
('courses.create',          'إنشاء كورس',                'courses'),
('courses.edit',            'تعديل كورس',                'courses'),
('courses.delete',          'حذف كورس',                  'courses'),
('courses.publish',         'نشر كورس',                  'courses'),
('courses.enroll',          'التسجيل في كورس',           'courses'),
-- Grades
('grades.view',             'عرض الدرجات',               'grades'),
('grades.edit',             'تعديل الدرجات',             'grades'),
-- Attendance
('attendance.view',         'عرض الحضور',                'attendance'),
('attendance.edit',         'تعديل الحضور',              'attendance'),
-- Receipts
('receipts.view',           'عرض الإيصالات',             'receipts'),
('receipts.create',         'إنشاء إيصال',               'receipts'),
('receipts.approve',        'قبول إيصال',                'receipts'),
('receipts.reject',         'رفض إيصال',                 'receipts'),
-- Requests
('requests.view',           'عرض الطلبات',               'requests'),
('requests.create',         'إنشاء طلب',                 'requests'),
('requests.reply',          'الرد على طلب',              'requests'),
-- Announcements
('announcements.create',    'إنشاء إعلان',               'announcements'),
('announcements.delete',    'حذف إعلان',                 'announcements'),
-- Reports
('reports.view',            'عرض التقارير',              'reports')
ON CONFLICT (key) DO NOTHING;

-- ── 6. Seed: الأدوار ──────────────────────────────
INSERT INTO rbac_roles (name, label_ar, is_system) VALUES
('owner',       'مالك المنصة',    TRUE),
('admin',       'مدير النظام',    TRUE),
('institution', 'مدير المؤسسة',  TRUE),
('teacher',     'معلم',          TRUE),
('parent',      'ولي الأمر',     TRUE),
('student',     'طالب',          TRUE)
ON CONFLICT (name) DO NOTHING;

-- ── 7. Seed: ربط الأدوار بالصلاحيات ──────────────
-- Owner: كل الصلاحيات
INSERT INTO role_permissions (rbac_role_id, permission_id)
SELECT r.rbac_role_id, p.permission_id
FROM rbac_roles r, permissions p
WHERE r.name = 'owner'
ON CONFLICT DO NOTHING;

-- Admin
INSERT INTO role_permissions (rbac_role_id, permission_id)
SELECT r.rbac_role_id, p.permission_id
FROM rbac_roles r JOIN permissions p ON p.key IN (
    'users.view','users.create','users.edit','users.toggle_active','users.change_role',
    'institutions.view',
    'courses.view','courses.edit','courses.publish',
    'grades.view','attendance.view',
    'receipts.view','receipts.approve','receipts.reject',
    'requests.view','requests.reply',
    'announcements.create','announcements.delete',
    'reports.view'
) WHERE r.name = 'admin'
ON CONFLICT DO NOTHING;

-- Institution
INSERT INTO role_permissions (rbac_role_id, permission_id)
SELECT r.rbac_role_id, p.permission_id
FROM rbac_roles r JOIN permissions p ON p.key IN (
    'courses.view','courses.create','courses.edit','courses.publish',
    'users.view','grades.view','attendance.view',
    'receipts.view','receipts.approve','receipts.reject',
    'requests.view','requests.reply',
    'announcements.create','reports.view'
) WHERE r.name = 'institution'
ON CONFLICT DO NOTHING;

-- Teacher
INSERT INTO role_permissions (rbac_role_id, permission_id)
SELECT r.rbac_role_id, p.permission_id
FROM rbac_roles r JOIN permissions p ON p.key IN (
    'courses.view','courses.create','courses.edit','courses.publish',
    'grades.view','grades.edit',
    'attendance.view','attendance.edit',
    'requests.view'
) WHERE r.name = 'teacher'
ON CONFLICT DO NOTHING;

-- Parent
INSERT INTO role_permissions (rbac_role_id, permission_id)
SELECT r.rbac_role_id, p.permission_id
FROM rbac_roles r JOIN permissions p ON p.key IN (
    'courses.view','grades.view','attendance.view'
) WHERE r.name = 'parent'
ON CONFLICT DO NOTHING;

-- Student
INSERT INTO role_permissions (rbac_role_id, permission_id)
SELECT r.rbac_role_id, p.permission_id
FROM rbac_roles r JOIN permissions p ON p.key IN (
    'courses.view','courses.enroll',
    'grades.view','attendance.view',
    'receipts.create','requests.create'
) WHERE r.name = 'student'
ON CONFLICT DO NOTHING;
