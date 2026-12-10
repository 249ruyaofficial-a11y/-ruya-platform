-- =====================================================
-- Phase 7: Exam System Migration
-- =====================================================

-- 1. إضافة أعمدة مفقودة في quizzes
ALTER TABLE quizzes
    ADD COLUMN IF NOT EXISTS is_published       BOOLEAN NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS allow_review       BOOLEAN NOT NULL DEFAULT TRUE,
    ADD COLUMN IF NOT EXISTS available_from     TIMESTAMP WITH TIME ZONE     NULL,
    ADD COLUMN IF NOT EXISTS available_until    TIMESTAMP WITH TIME ZONE     NULL,
    ADD COLUMN IF NOT EXISTS instructions       TEXT         NULL,
    ADD COLUMN IF NOT EXISTS deleted_at         TIMESTAMP WITH TIME ZONE    NULL;

-- 2. إضافة submitted_at في attempts (وقت الإرسال الفعلي)
ALTER TABLE quiz_attempts
    ADD COLUMN IF NOT EXISTS submitted_at   TIMESTAMP WITH TIME ZONE     NULL,
    ADD COLUMN IF NOT EXISTS started_at     TIMESTAMP WITH TIME ZONE     NULL,
    ADD COLUMN IF NOT EXISTS is_auto_submit BOOLEAN NOT NULL DEFAULT FALSE;

-- 3. جدول نتائج تفصيلية لكل سؤال
CREATE TABLE IF NOT EXISTS quiz_answer_details (
    detail_id       SERIAL NOT NULL,
    attempt_id      INT             NOT NULL,
    question_id     INT             NOT NULL,
    student_answer  VARCHAR(500)    NULL,
    is_correct      BOOLEAN NOT NULL DEFAULT FALSE,
    points_earned   INT             NOT NULL DEFAULT 0,
    time_spent_sec  SMALLINT NOT NULL DEFAULT 0,
    PRIMARY KEY (detail_id),
    UNIQUE (attempt_id, question_id),
    CONSTRAINT fk_qad_attempt  FOREIGN KEY (attempt_id)  REFERENCES quiz_attempts(attempt_id)  ON DELETE CASCADE,
    CONSTRAINT fk_qad_question FOREIGN KEY (question_id) REFERENCES quiz_questions(question_id) ON DELETE CASCADE
);

-- 4. جدول تقارير الامتحانات المُجمَّعة (للأستاذ)
CREATE TABLE IF NOT EXISTS quiz_reports (
    report_id       SERIAL NOT NULL,
    quiz_id         INT             NOT NULL,
    generated_at    TIMESTAMP WITH TIME ZONE        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    total_attempts  INT             NOT NULL DEFAULT 0,
    avg_score       DECIMAL(5,2)    NULL,
    pass_rate       DECIMAL(5,2)    NULL,
    report_json     JSONB            NULL,
    PRIMARY KEY (report_id),
    UNIQUE (quiz_id),
    CONSTRAINT fk_qr_quiz FOREIGN KEY (quiz_id) REFERENCES quizzes(quiz_id) ON DELETE CASCADE
);

-- 5. فهارس للأداء
CREATE INDEX IF NOT EXISTS idx_quizzes_course_pub   ON quizzes       (course_id, is_published);
CREATE INDEX IF NOT EXISTS idx_qa_student_quiz      ON quiz_attempts  (student_id, quiz_id);
CREATE INDEX IF NOT EXISTS idx_qa_passed            ON quiz_attempts  (passed) WHERE passed = FALSE;

SELECT 'Phase 7 migration complete' AS status;
