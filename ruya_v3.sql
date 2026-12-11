-- =====================================================
-- منصة رؤية التعليمية - قاعدة البيانات المُطوَّرة
-- الإصدار 3.0 - نظام متعدد المستويات والمؤسسات
-- =====================================================

-- PostgreSQL: create the database externally before running this script.
-- e.g.:  createdb -E UTF8 -l C -T template0 ruya
-- Then connect to it and run this file.
CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE EXTENSION IF NOT EXISTS pgcrypto;

-- ===== ROLES (موسّعة) =====
CREATE TABLE IF NOT EXISTS roles (
    role_id   INT PRIMARY KEY,
    role_name VARCHAR(50) NOT NULL,
    role_label VARCHAR(100) NOT NULL,
    permissions JSONB
);
INSERT INTO roles VALUES
(1, 'owner',   'المالك/المطوّر',      '["all"]'),
(2, 'admin',   'مدير المنصة',         '["manage_platform","manage_institutions","manage_users","view_reports"]'),
(3, 'institution', 'مؤسسة تعليمية',  '["manage_own_institution","manage_teachers","manage_students","view_financials"]'),
(4, 'teacher', 'أستاذ',              '["manage_courses","manage_assigned_students","create_quizzes"]'),
(5, 'parent',  'ولي أمر',            '["view_student_progress","submit_receipts","submit_requests"]'),
(6, 'student', 'طالب',              '["view_courses","take_quizzes","submit_requests"]')
ON CONFLICT DO NOTHING;

-- ===== USERS =====
CREATE TABLE IF NOT EXISTS users (
    user_id       SERIAL PRIMARY KEY,
    username      VARCHAR(100) NOT NULL,
    email         VARCHAR(150) UNIQUE NOT NULL,
    password      VARCHAR(255) NOT NULL,
    role_id       INT DEFAULT 6,
    phone         VARCHAR(30),
    avatar_url    VARCHAR(300),
    bio           TEXT,
    is_active     BOOLEAN DEFAULT TRUE,
    last_login    TIMESTAMP WITH TIME ZONE NULL,
    created_at    TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP WITH TIME ZONE DEFAULT NOW(), -- auto-updated by trg_users_updated_at (migration 005)
    CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles(role_id)
);

-- ⚠️  SECURITY: كلمة المرور الافتراضية يجب تغييرها فوراً بعد أول تشغيل.
--     شغّل: php cli/set-owner-password.php
--     أو:   UPDATE users SET password=crypt('STRONG_PASSWORD',gen_salt('bf',12))
--               WHERE user_id=1;
--     لا تُشغّل هذا الملف في production قبل تغيير الكلمة.
INSERT INTO users (user_id, username, email, password, role_id) VALUES
(1, 'مالك المنصة', 'owner@ruya.edu',
 '$2y$12$REPLACEME__RUN_cli_set_owner_password_php__PLACEHOLDER00', 1)
ON CONFLICT DO NOTHING;

-- ===== INSTITUTIONS (المؤسسات التعليمية) =====
CREATE TABLE IF NOT EXISTS institutions (
    institution_id   SERIAL PRIMARY KEY,
    name             VARCHAR(255) NOT NULL,
    name_short       VARCHAR(100),
    logo_url         VARCHAR(300),
    address          TEXT,
    phone            VARCHAR(50),
    email            VARCHAR(150),
    website          VARCHAR(200),
    type TEXT CHECK (type IN ('school','university','training','other')) DEFAULT 'school',
    subscription_plan TEXT CHECK (subscription_plan IN ('free','basic','pro','enterprise')) DEFAULT 'basic',
    max_students     INT DEFAULT 500,
    is_active        BOOLEAN DEFAULT TRUE,
    owner_user_id    INT,
    settings_json    JSONB,
    created_at       TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_inst_owner FOREIGN KEY (owner_user_id) REFERENCES users(user_id) ON DELETE SET NULL
);

-- ===== INSTITUTION STAFF (موظفو المؤسسة بصلاحيات مخصصة) =====
CREATE TABLE IF NOT EXISTS institution_staff (
    staff_id         SERIAL PRIMARY KEY,
    institution_id   INT NOT NULL,
    user_id          INT NOT NULL,
    position         VARCHAR(100),          -- "شؤون الطلاب", "الإدارة المالية", إلخ
    custom_permissions JSONB,
    is_active        BOOLEAN DEFAULT TRUE,
    assigned_at      TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (institution_id, user_id),
    FOREIGN KEY (institution_id) REFERENCES institutions(institution_id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- ===== INSTITUTION_USER (ربط المستخدمين بالمؤسسات) =====
CREATE TABLE IF NOT EXISTS institution_users (
    id               SERIAL PRIMARY KEY,
    institution_id   INT NOT NULL,
    user_id          INT NOT NULL,
    role_in_inst TEXT CHECK (role_in_inst IN ('admin','teacher','student','parent')) NOT NULL,
    grade_level      VARCHAR(50),
    section          VARCHAR(50),
    student_number   VARCHAR(50),
    joined_at        TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (institution_id, user_id),
    FOREIGN KEY (institution_id) REFERENCES institutions(institution_id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- ===== PARENT-STUDENT RELATIONSHIP =====
CREATE TABLE IF NOT EXISTS parent_student (
    id         SERIAL PRIMARY KEY,
    parent_id  INT NOT NULL,
    student_id INT NOT NULL,
    relation   VARCHAR(50) DEFAULT 'ولي أمر',
    UNIQUE (parent_id, student_id),
    FOREIGN KEY (parent_id)  REFERENCES users(user_id) ON DELETE CASCADE,
    FOREIGN KEY (student_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- ===== COURSES =====
CREATE TABLE IF NOT EXISTS courses (
    course_id          SERIAL PRIMARY KEY,
    institution_id     INT,
    instructor_id      INT NOT NULL,
    title              VARCHAR(255) NOT NULL,
    description        TEXT,
    category           VARCHAR(100),
    tags               JSONB,
    level TEXT CHECK (level IN ('مبتدئ','متوسط','متقدم')) DEFAULT 'مبتدئ',
    language           VARCHAR(50) DEFAULT 'العربية',
    price              DECIMAL(10,2) DEFAULT 0.00 CHECK (price >= 0),
    currency           VARCHAR(10) DEFAULT 'SDG',
    duration_hours     DECIMAL(5,1),
    thumbnail_url      VARCHAR(300),
    trailer_url        VARCHAR(300),
    learning_outcomes  TEXT,
    requirements       TEXT,
    is_published       BOOLEAN DEFAULT FALSE,
    is_featured        BOOLEAN DEFAULT FALSE,
    access_type TEXT CHECK (access_type IN ('public','institution','private')) DEFAULT 'public',
    certificate_enabled BOOLEAN DEFAULT FALSE,
    created_at         TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at         TIMESTAMP WITH TIME ZONE DEFAULT NOW(), -- auto-updated by trg_courses_updated_at (migration 005)
    FOREIGN KEY (instructor_id) REFERENCES users(user_id) ON DELETE CASCADE,
    FOREIGN KEY (institution_id) REFERENCES institutions(institution_id) ON DELETE SET NULL
);

-- ===== COURSE SECTIONS =====
CREATE TABLE IF NOT EXISTS course_sections (
    section_id   SERIAL PRIMARY KEY,
    course_id    INT NOT NULL,
    title        VARCHAR(255) NOT NULL,
    description  TEXT,
    sort_order   INT DEFAULT 0,
    FOREIGN KEY (course_id) REFERENCES courses(course_id) ON DELETE CASCADE
);

-- ===== LESSONS =====
CREATE TABLE IF NOT EXISTS lessons (
    lesson_id      SERIAL PRIMARY KEY,
    course_id      INT NOT NULL,
    section_id     INT,
    title          VARCHAR(255) NOT NULL,
    type TEXT CHECK (type IN ('video','audio','reading','file','quiz','assignment','live')) DEFAULT 'video',
    video_url      TEXT,
    video_provider TEXT CHECK (video_provider IN ('youtube','vimeo','upload','url')) DEFAULT 'youtube',
    audio_url      TEXT,
    content        TEXT,
    file_url       TEXT,
    file_name      VARCHAR(255),
    duration_min   INT DEFAULT 0,
    sort_order     INT DEFAULT 0,
    is_preview     BOOLEAN DEFAULT FALSE,
    is_mandatory   BOOLEAN DEFAULT TRUE,
    xp_points      INT DEFAULT 10,
    created_at     TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (course_id)  REFERENCES courses(course_id) ON DELETE CASCADE,
    FOREIGN KEY (section_id) REFERENCES course_sections(section_id) ON DELETE SET NULL
);

-- ===== ENROLLMENTS =====
CREATE TABLE IF NOT EXISTS enrollments (
    enrollment_id   SERIAL PRIMARY KEY,
    student_id      INT NOT NULL,
    course_id       INT NOT NULL,
    enrolled_by     INT,
    payment_status TEXT CHECK (payment_status IN ('free','paid','pending','waived')) DEFAULT 'free',
    payment_amount  DECIMAL(10,2) DEFAULT 0,
    completed_at    TIMESTAMP WITH TIME ZONE NULL,
    certificate_issued BOOLEAN DEFAULT FALSE,
    enrolled_at     TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (student_id, course_id),
    FOREIGN KEY (student_id) REFERENCES users(user_id) ON DELETE CASCADE,
    FOREIGN KEY (course_id)  REFERENCES courses(course_id) ON DELETE CASCADE
);

-- ===== LESSON PROGRESS =====
CREATE TABLE IF NOT EXISTS lesson_progress (
    progress_id     SERIAL PRIMARY KEY,
    student_id      INT NOT NULL,
    lesson_id       INT NOT NULL,
    completed       BOOLEAN DEFAULT FALSE,
    watch_seconds   INT DEFAULT 0,
    last_position   INT DEFAULT 0,
    completed_at    TIMESTAMP WITH TIME ZONE NULL,
    created_at      TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (student_id, lesson_id),
    FOREIGN KEY (student_id) REFERENCES users(user_id) ON DELETE CASCADE,
    FOREIGN KEY (lesson_id)  REFERENCES lessons(lesson_id) ON DELETE CASCADE
);

-- ===== ASSIGNMENTS (الواجبات) =====
CREATE TABLE IF NOT EXISTS assignments (
    assignment_id   SERIAL PRIMARY KEY,
    course_id       INT NOT NULL,
    lesson_id       INT,
    teacher_id      INT NOT NULL,
    title           VARCHAR(255) NOT NULL,
    description     TEXT,
    due_date        TIMESTAMP WITH TIME ZONE,
    max_score       INT DEFAULT 100,
    pass_score      INT DEFAULT 60,
    allow_late      BOOLEAN DEFAULT FALSE,
    created_at      TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_assign_course   FOREIGN KEY (course_id)  REFERENCES courses(course_id)  ON DELETE CASCADE,
    CONSTRAINT fk_assign_teacher  FOREIGN KEY (teacher_id) REFERENCES users(user_id)    ON DELETE CASCADE,
    CONSTRAINT fk_assign_lesson   FOREIGN KEY (lesson_id)  REFERENCES lessons(lesson_id) ON DELETE SET NULL
);

-- ===== ASSIGNMENT SUBMISSIONS =====
CREATE TABLE IF NOT EXISTS assignment_submissions (
    submission_id   SERIAL PRIMARY KEY,
    assignment_id   INT NOT NULL,
    student_id      INT NOT NULL,
    content         TEXT,
    file_url        TEXT,
    score           INT,
    feedback        TEXT,
    status TEXT CHECK (status IN ('submitted','graded','late','rejected')) DEFAULT 'submitted',
    submitted_at    TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    graded_at       TIMESTAMP WITH TIME ZONE NULL,
    UNIQUE (assignment_id, student_id),
    FOREIGN KEY (assignment_id) REFERENCES assignments(assignment_id) ON DELETE CASCADE,
    FOREIGN KEY (student_id)    REFERENCES users(user_id) ON DELETE CASCADE
);

-- ===== QUIZZES =====
CREATE TABLE IF NOT EXISTS quizzes (
    quiz_id         SERIAL PRIMARY KEY,
    course_id       INT NOT NULL,
    lesson_id       INT,
    title           VARCHAR(255) NOT NULL,
    description     TEXT,
    time_limit_min  INT DEFAULT 0,
    pass_score      INT DEFAULT 60,
    max_attempts    INT DEFAULT 3,
    shuffle_questions BOOLEAN DEFAULT FALSE,
    show_answers    BOOLEAN DEFAULT TRUE,
    created_at      TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (course_id) REFERENCES courses(course_id) ON DELETE CASCADE
);

-- ===== QUIZ QUESTIONS =====
CREATE TABLE IF NOT EXISTS quiz_questions (
    question_id     SERIAL PRIMARY KEY,
    quiz_id         INT NOT NULL,
    question_text   TEXT NOT NULL,
    question_type TEXT CHECK (question_type IN ('mcq','true_false','short_answer')) DEFAULT 'mcq',
    options_json    JSONB,
    correct_answer  INT NOT NULL,
    explanation     TEXT,
    points          INT DEFAULT 1,
    sort_order      INT DEFAULT 0,
    FOREIGN KEY (quiz_id) REFERENCES quizzes(quiz_id) ON DELETE CASCADE
);

-- ===== QUIZ ATTEMPTS =====
CREATE TABLE IF NOT EXISTS quiz_attempts (
    attempt_id      SERIAL PRIMARY KEY,
    student_id      INT NOT NULL,
    quiz_id         INT NOT NULL,
    answers_json    JSONB,
    score           INT,
    max_score       INT,
    percentage      DECIMAL(5,2) CHECK (percentage >= 0 AND percentage <= 100),
    passed          BOOLEAN DEFAULT FALSE,
    time_taken_min  INT,
    attempted_at    TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES users(user_id) ON DELETE CASCADE,
    FOREIGN KEY (quiz_id)    REFERENCES quizzes(quiz_id) ON DELETE CASCADE
);

-- ===== GRADES / MARKS =====
CREATE TABLE IF NOT EXISTS grades (
    grade_id        SERIAL PRIMARY KEY,
    student_id      INT NOT NULL,
    course_id       INT NOT NULL,
    teacher_id      INT NOT NULL,
    subject         VARCHAR(100),
    grade_type TEXT CHECK (grade_type IN ('exam','midterm','final','quiz','assignment','participation')) DEFAULT 'exam',
    score           DECIMAL(5,2) CHECK (score >= 0),
    max_score       DECIMAL(5,2) DEFAULT 100 CHECK (max_score > 0),
    grade_letter    VARCHAR(5),
    notes           TEXT,
    graded_at       TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES users(user_id) ON DELETE CASCADE,
    FOREIGN KEY (course_id)  REFERENCES courses(course_id) ON DELETE CASCADE,
    FOREIGN KEY (teacher_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- ===== ATTENDANCE =====
CREATE TABLE IF NOT EXISTS attendance (
    attendance_id   SERIAL PRIMARY KEY,
    student_id      INT NOT NULL,
    course_id       INT NOT NULL,
    teacher_id      INT NOT NULL,
    date            DATE NOT NULL,
    status TEXT CHECK (status IN ('present','absent','late','excused')) DEFAULT 'present',
    notes           TEXT,
    created_at      TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (student_id, course_id, date),
    CONSTRAINT fk_att_student FOREIGN KEY (student_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_att_course  FOREIGN KEY (course_id)  REFERENCES courses(course_id) ON DELETE CASCADE
);

-- ===== NOTIFICATIONS (الإشعارات) =====
CREATE TABLE IF NOT EXISTS notifications (
    notification_id SERIAL PRIMARY KEY,
    user_id         INT NOT NULL,
    title           VARCHAR(255) NOT NULL,
    body            TEXT,
    type TEXT CHECK (type IN ('info','success','warning','assignment','grade','payment','system')) DEFAULT 'info',
    link            VARCHAR(300),
    is_read         BOOLEAN DEFAULT FALSE,
    created_at      TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- ===== ANNOUNCEMENTS =====
CREATE TABLE IF NOT EXISTS announcements (
    announcement_id  SERIAL PRIMARY KEY,
    institution_id   INT,
    author_id        INT,
    title            VARCHAR(255) NOT NULL,
    content          TEXT NOT NULL,
    target_role      VARCHAR(50) DEFAULT 'all',
    is_pinned        BOOLEAN DEFAULT FALSE,
    post_date        TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (institution_id) REFERENCES institutions(institution_id) ON DELETE CASCADE,
    FOREIGN KEY (author_id)      REFERENCES users(user_id) ON DELETE SET NULL
);

-- ===== PAYMENT RECEIPTS (إيصالات الدفع) =====
CREATE TABLE IF NOT EXISTS payment_receipts (
    receipt_id      SERIAL PRIMARY KEY,
    student_id      INT NOT NULL,
    institution_id  INT,
    uploaded_by     INT NOT NULL,
    amount          DECIMAL(10,2),
    currency        VARCHAR(10) DEFAULT 'SDG',
    receipt_url     VARCHAR(300),
    description     TEXT,
    status TEXT CHECK (status IN ('pending','verified','rejected')) DEFAULT 'pending',
    verified_by     INT,
    verified_at     TIMESTAMP WITH TIME ZONE NULL,
    uploaded_at     TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id)    REFERENCES users(user_id) ON DELETE CASCADE,
    FOREIGN KEY (institution_id) REFERENCES institutions(institution_id) ON DELETE SET NULL,
    FOREIGN KEY (uploaded_by)   REFERENCES users(user_id) ON DELETE CASCADE
);

-- ===== STUDENT REQUESTS (طلبات الطلاب/أولياء الأمور) =====
CREATE TABLE IF NOT EXISTS student_requests (
    request_id      SERIAL PRIMARY KEY,
    student_id      INT NOT NULL,
    submitted_by    INT NOT NULL,
    institution_id  INT,
    type TEXT CHECK (type IN ('medical_excuse','certificate','transcript','other')) DEFAULT 'other',
    title           VARCHAR(255) NOT NULL,
    description     TEXT,
    attachment_url  VARCHAR(300),
    status TEXT CHECK (status IN ('pending','approved','rejected','processing')) DEFAULT 'pending',
    response_notes  TEXT,
    processed_by    INT,
    processed_at    TIMESTAMP WITH TIME ZONE NULL,
    created_at      TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id)   REFERENCES users(user_id) ON DELETE CASCADE,
    FOREIGN KEY (submitted_by) REFERENCES users(user_id) ON DELETE CASCADE,
    FOREIGN KEY (institution_id) REFERENCES institutions(institution_id) ON DELETE SET NULL
);

-- ===== TEACHER NOTES (ملاحظات الأستاذ) =====
CREATE TABLE IF NOT EXISTS teacher_notes (
    note_id         SERIAL PRIMARY KEY,
    teacher_id      INT NOT NULL,
    student_id      INT NOT NULL,
    course_id       INT,
    note            TEXT NOT NULL,
    is_private      BOOLEAN DEFAULT FALSE,
    created_at      TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (teacher_id) REFERENCES users(user_id) ON DELETE CASCADE,
    FOREIGN KEY (student_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- ===== CERTIFICATES =====
CREATE TABLE IF NOT EXISTS certificates (
    certificate_id  SERIAL PRIMARY KEY,
    student_id      INT NOT NULL,
    course_id       INT NOT NULL,
    cert_number     VARCHAR(100) UNIQUE,
    issued_at       TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES users(user_id) ON DELETE CASCADE,
    FOREIGN KEY (course_id)  REFERENCES courses(course_id) ON DELETE CASCADE
);

-- ===== ACTIVITY LOG =====
CREATE TABLE IF NOT EXISTS activity_log (
    log_id          SERIAL PRIMARY KEY,
    user_id         INT,
    action          VARCHAR(255) NOT NULL,
    entity_type     VARCHAR(100),
    entity_id       INT,
    ip_address      VARCHAR(50),
    created_at      TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE SET NULL
);

-- ===== VIEWS =====
CREATE OR REPLACE VIEW v_students AS
    SELECT user_id as student_id, username, email, phone, avatar_url, is_active, created_at
    FROM users WHERE role_id = 6;

CREATE OR REPLACE VIEW v_teachers AS
    SELECT user_id as teacher_id, username, email, phone, bio, avatar_url, is_active, created_at
    FROM users WHERE role_id = 4;

-- ===== SAMPLE DATA =====

-- مؤسسة تجريبية
INSERT INTO institutions (institution_id, name, name_short, type, subscription_plan, owner_user_id) VALUES
(1, 'مدرسة النور الدولية', 'النور', 'school', 'pro', 1)
ON CONFLICT DO NOTHING;

-- ⚠️  DEV SEED ONLY — لا تُشغَّل هذه البيانات في production
--     كلمة المرور الافتراضية لبيانات الاختبار: TestPass@2025
--     شغّل: php cli/seed-dev.php بدلاً من هذا الملف مباشرة
INSERT INTO users (user_id, username, email, password, role_id, phone) VALUES
(2, 'د. أحمد محمد علي',  'teacher@ruya.edu',   '$2y$12$devSeedHashTeacher000000000000000000000000000000000000', 4, '+249123456789'),
(3, 'زكريا حسين أحمد',   'student@ruya.edu',   '$2y$12$devSeedHashStudent000000000000000000000000000000000000', 6, '+249987654321'),
(4, 'إدارة مدرسة النور', 'institution@ruya.edu','$2y$12$devSeedHashInstitution00000000000000000000000000000000', 3, '+249111222333'),
(5, 'محمد حسين (ولي أمر)','parent@ruya.edu',    '$2y$12$devSeedHashParent0000000000000000000000000000000000000', 5, '+249444555666')
ON CONFLICT DO NOTHING;

-- ربط المستخدمين بالمؤسسة
INSERT INTO institution_users (institution_id, user_id, role_in_inst, grade_level, section, student_number) VALUES
(1, 2, 'teacher', NULL, NULL, NULL),
(1, 3, 'student', 'الصف العاشر', 'أ', 'STU-2025-001')
ON CONFLICT DO NOTHING;

-- ربط ولي الأمر بالطالب
INSERT INTO parent_student (parent_id, student_id, relation) VALUES (5, 3, 'والد')
ON CONFLICT DO NOTHING;

-- كورسات
INSERT INTO courses (course_id, institution_id, instructor_id, title, description, category, level, price, duration_hours, learning_outcomes, is_published, certificate_enabled) VALUES
(1, 1, 2, 'مقدمة في البرمجة بلغة Python',
 'تعلّم أساسيات البرمجة من الصفر مع Python، اللغة الأكثر شيوعاً في عالم البرمجة والذكاء الاصطناعي.',
 'تقنية', 'مبتدئ', 0.00, 12.0,
 'فهم أساسيات البرمجة\nكتابة برامج Python بسيطة\nحل المشكلات البرمجية', TRUE, TRUE),
(2, 1, 2, 'تصميم المواقع بـ HTML و CSS',
 'ابنِ مواقع ويب احترافية من الصفر باستخدام HTML5 و CSS3.',
 'تقنية', 'مبتدئ', 0.00, 8.0,
 'بناء صفحات ويب متكاملة\nتصميم واجهات جذابة', TRUE, TRUE),
(3, 1, 2, 'أساسيات التسويق الرقمي',
 'كل ما تحتاج معرفته عن التسويق الإلكتروني.',
 'أعمال', 'متوسط', 199.00, 6.0,
 'إنشاء حملات تسويقية\nإدارة وسائل التواصل', TRUE, FALSE)
ON CONFLICT DO NOTHING;

-- وحدات وأقسام
INSERT INTO course_sections (section_id, course_id, title, sort_order) VALUES
(1, 1, 'الوحدة الأولى: مقدمة في Python', 1),
(2, 1, 'الوحدة الثانية: المتغيرات والبيانات', 2),
(3, 2, 'الوحدة الأولى: أساسيات HTML', 1),
(4, 2, 'الوحدة الثانية: CSS الاحترافي', 2)
ON CONFLICT DO NOTHING;

-- دروس
INSERT INTO lessons (lesson_id, course_id, section_id, title, type, video_url, content, duration_min, sort_order, xp_points) VALUES
(1, 1, 1, 'مرحباً بك في Python', 'video', 'https://www.youtube.com/watch?v=rfscVS0vtbw', 'درس تعريفي بلغة Python.', 15, 1, 20),
(2, 1, 1, 'تثبيت Python والأدوات', 'reading', NULL, 'في هذا الدرس سنتعلم كيفية تثبيت Python...', 10, 2, 10),
(3, 1, 2, 'المتغيرات في Python', 'video', 'https://www.youtube.com/watch?v=kqtD5dpn9C8', 'شرح المتغيرات وأنواع البيانات.', 20, 3, 20),
(4, 2, 3, 'ما هو HTML؟', 'reading', NULL, 'HTML هي لغة ترميز صفحات الويب...', 8, 1, 10),
(5, 2, 4, 'مقدمة في CSS', 'video', 'https://www.youtube.com/watch?v=1Rs2ND1ryYc', 'شرح CSS وتنسيق صفحات الويب.', 18, 2, 20)
ON CONFLICT DO NOTHING;

-- اختبار
INSERT INTO quizzes (quiz_id, course_id, title, pass_score, max_attempts) VALUES (1, 1, 'اختبار الوحدة الأولى - Python', 60, 3)
ON CONFLICT DO NOTHING;
INSERT INTO quiz_questions (quiz_id, question_text, options_json, correct_answer, sort_order) VALUES
(1, 'ما هو امتداد ملفات Python؟', '[".java", ".py", ".php", ".js"]', 1, 1),
(1, 'ما هو الأمر الصحيح لطباعة نص في Python؟', '["echo()", "print()", "console.log()", "printf()"]', 1, 2),
(1, 'من طوّر لغة Python؟', '["Google", "Microsoft", "Guido van Rossum", "Apple"]', 2, 3)
ON CONFLICT DO NOTHING;

-- التحاق طالب
INSERT INTO enrollments (student_id, course_id, payment_status) VALUES (3, 1, 'free'), (3, 2, 'free')
ON CONFLICT DO NOTHING;

-- إعلانات
INSERT INTO announcements (institution_id, author_id, title, content, is_pinned) VALUES
(1, 1, 'مرحباً بكم في منصة رؤية!', 'نرحب بجميع الطلاب والأساتذة في منصتنا التعليمية.', TRUE),
(1, 2, 'اختبارات الفصل الأول', 'تبدأ اختبارات الفصل الأول في الأسبوع القادم. حظاً موفقاً للجميع!', FALSE),
(NULL, 1, 'تحديث المنصة', 'تم إطلاق الإصدار الجديد من منصة رؤية بمزايا متطورة.', TRUE)
ON CONFLICT DO NOTHING;

-- ملاحظة كلمات المرور (password لجميع الحسابات التجريبية)
-- owner@ruya.edu       → password  (مالك المنصة)
-- institution@ruya.edu → password  (مؤسسة تعليمية)
-- teacher@ruya.edu     → password  (أستاذ)
-- student@ruya.edu     → password  (طالب)
-- parent@ruya.edu      → password  (ولي أمر)

-- =====================================================
-- INDEXES — FK coverage + high-frequency query support
-- PostgreSQL does NOT auto-index FK columns (unlike MySQL InnoDB)
-- =====================================================

-- users
CREATE INDEX IF NOT EXISTS idx_users_role       ON users (role_id);
CREATE INDEX IF NOT EXISTS idx_users_active     ON users (is_active) WHERE is_active = TRUE;

-- institution_staff & institution_users
CREATE INDEX IF NOT EXISTS idx_istaff_institution ON institution_staff (institution_id);
CREATE INDEX IF NOT EXISTS idx_istaff_user        ON institution_staff (user_id);
CREATE INDEX IF NOT EXISTS idx_iu_institution     ON institution_users (institution_id);
CREATE INDEX IF NOT EXISTS idx_iu_user            ON institution_users (user_id);

-- courses
CREATE INDEX IF NOT EXISTS idx_courses_instructor  ON courses (instructor_id);
CREATE INDEX IF NOT EXISTS idx_courses_institution ON courses (institution_id);
CREATE INDEX IF NOT EXISTS idx_courses_published   ON courses (is_published) WHERE is_published = TRUE;

-- lessons & sections
CREATE INDEX IF NOT EXISTS idx_lessons_course   ON lessons (course_id);
CREATE INDEX IF NOT EXISTS idx_lessons_section  ON lessons (section_id);
CREATE INDEX IF NOT EXISTS idx_sections_course  ON course_sections (course_id);

-- enrollments
CREATE INDEX IF NOT EXISTS idx_enroll_student_course ON enrollments (student_id, course_id);

-- lesson_progress
CREATE INDEX IF NOT EXISTS idx_lp_student ON lesson_progress (student_id);
CREATE INDEX IF NOT EXISTS idx_lp_lesson  ON lesson_progress (lesson_id);

-- grades
CREATE INDEX IF NOT EXISTS idx_grades_student ON grades (student_id);
CREATE INDEX IF NOT EXISTS idx_grades_course  ON grades (course_id);
CREATE INDEX IF NOT EXISTS idx_grades_teacher ON grades (teacher_id);

-- attendance
CREATE INDEX IF NOT EXISTS idx_att_student ON attendance (student_id);
CREATE INDEX IF NOT EXISTS idx_att_course  ON attendance (course_id);

-- notifications
CREATE INDEX IF NOT EXISTS idx_notif_user ON notifications (user_id);

-- quizzes & attempts
CREATE INDEX IF NOT EXISTS idx_quiz_course ON quizzes (course_id);
CREATE INDEX IF NOT EXISTS idx_qa_student  ON quiz_attempts (student_id);
CREATE INDEX IF NOT EXISTS idx_qa_quiz     ON quiz_attempts (quiz_id);

-- certificates, activity_log, announcements
CREATE INDEX IF NOT EXISTS idx_cert_student  ON certificates (student_id);
CREATE INDEX IF NOT EXISTS idx_cert_course   ON certificates (course_id);
CREATE INDEX IF NOT EXISTS idx_al_user       ON activity_log (user_id);
CREATE INDEX IF NOT EXISTS idx_ann_author    ON announcements (author_id);
CREATE INDEX IF NOT EXISTS idx_ann_pinned    ON announcements (is_pinned, post_date);
