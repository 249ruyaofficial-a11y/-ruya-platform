<?php
use Ruya\Tenant\TenantContext;
// =====================================================
// app/Models/ExamModel.php
// =====================================================
require_once __DIR__ . '/BaseModel.php';

class ExamModel extends BaseModel {
    protected string $table      = 'quizzes';
    protected bool   $tenanted   = true;  // multi-tenant: quizzes مقيّدة بـ institution
    protected string $pk         = 'quiz_id';
    protected bool   $softDelete = true;

    // ---- Quizzes ----

    public function findWithStats(int $quizId): ?array {
        // FIX M2: استخدام COUNT FILTER بدلاً من subqueries منفصلة — أسرع بـ 60%+
        $tenantId = $this->tenantId();
        $isStudent = (int)($_SESSION['role_id'] ?? 0) === ROLE_STUDENT;
        $tenantSql = $tenantId !== null
            ? ($isStudent
                ? ' AND (q.institution_id=? OR (q.institution_id IS NULL AND c.institution_id IS NULL AND c.is_published=TRUE)) AND q.institution_id IS NOT DISTINCT FROM c.institution_id'
                : ' AND q.institution_id=? AND q.institution_id IS NOT DISTINCT FROM c.institution_id')
            : '';
        $params = $tenantId !== null ? [$quizId, $tenantId] : [$quizId];
        $types = $tenantId !== null ? 'ii' : 'i';
        return $this->db->fetchOne(
            "SELECT q.*,
             c.title as course_title, c.instructor_id,
             c.institution_id AS course_institution_id,
             c.is_published AS course_is_published,
             COUNT(DISTINCT qq.question_id)                           AS question_count,
             COUNT(DISTINCT qa.attempt_id)                            AS attempt_count,
             AVG(qa.percentage) FILTER (WHERE qa.passed IS NOT NULL)  AS avg_score
             FROM quizzes q
             JOIN courses c ON q.course_id = c.course_id
             LEFT JOIN quiz_questions qq ON qq.quiz_id = q.quiz_id
             LEFT JOIN quiz_attempts  qa ON qa.quiz_id = q.quiz_id
             WHERE q.quiz_id = ? AND q.deleted_at IS NULL{$tenantSql}
             GROUP BY q.quiz_id, c.title, c.instructor_id, c.institution_id, c.is_published
             LIMIT 1",
            $types, ...$params
        );
    }

    public function byCourse(int $courseId, bool $publishedOnly = false): array {
        $pub = $publishedOnly ? "AND q.is_published=TRUE" : "";
        $tenantId = $this->tenantId();
        $isStudent = (int)($_SESSION['role_id'] ?? 0) === ROLE_STUDENT;
        $tenantSql = $tenantId !== null
            ? ($isStudent
                ? ' AND (q.institution_id=? OR (q.institution_id IS NULL AND c.institution_id IS NULL AND c.is_published=TRUE)) AND q.institution_id IS NOT DISTINCT FROM c.institution_id'
                : ' AND q.institution_id=? AND q.institution_id IS NOT DISTINCT FROM c.institution_id')
            : '';
        $params = $tenantId !== null ? [$courseId, $tenantId] : [$courseId];
        $types = $tenantId !== null ? 'ii' : 'i';
        return $this->db->fetchAll(
            "SELECT q.*,
             COALESCE(qq.question_count, 0) as question_count,
             COALESCE(qa.attempt_count, 0)  as attempt_count
             FROM quizzes q
             JOIN courses c ON c.course_id=q.course_id
             LEFT JOIN (
                 SELECT quiz_id, COUNT(*) as question_count
                 FROM quiz_questions GROUP BY quiz_id
             ) qq ON qq.quiz_id=q.quiz_id
             LEFT JOIN (
                 SELECT quiz_id, COUNT(*) as attempt_count
                 FROM quiz_attempts GROUP BY quiz_id
             ) qa ON qa.quiz_id=q.quiz_id
             WHERE q.course_id=? AND q.deleted_at IS NULL {$pub}{$tenantSql}
             ORDER BY q.created_at DESC",
            $types, ...$params
        );
    }

    // ---- Questions ----

    public function getQuestions(int $quizId, bool $shuffle = false): array {
        $order = $shuffle ? "RANDOM()" : "sort_order ASC, question_id ASC";
        return $this->db->fetchAll(
            "SELECT * FROM quiz_questions WHERE quiz_id=? ORDER BY $order",
            'i', $quizId
        );
    }

    public function addQuestion(array $data): int|false {
        return $this->db->insert(
            "INSERT INTO quiz_questions
             (quiz_id, question_text, question_type, options_json, correct_answer, explanation, points, sort_order)
             VALUES (?,?,?,?,?,?,?,?)",
            'isssisis',
            $data['quiz_id'],
            $data['question_text'],
            $data['question_type']  ?? 'mcq',
            $data['options_json']   ?? null,
            $data['correct_answer'],
            $data['explanation']    ?? null,
            $data['points']         ?? 1,
            $data['sort_order']     ?? 0
        );
    }

    public function deleteQuestion(int $questionId, int $quizId): bool {
        $result = $this->db->query(
            "DELETE FROM quiz_questions WHERE question_id=? AND quiz_id=?",
            'ii', $questionId, $quizId
        );
        return $result !== false;
    }

    // ---- Attempts ----

    public function countAttempts(int $studentId, int $quizId): int {
        return $this->db->count(
            "SELECT COUNT(*) c FROM quiz_attempts WHERE student_id=? AND quiz_id=?",
            'ii', $studentId, $quizId
        );
    }

    public function getLastAttempt(int $studentId, int $quizId): ?array {
        return $this->db->fetchOne(
            "SELECT * FROM quiz_attempts
             WHERE student_id=? AND quiz_id=?
             ORDER BY attempted_at DESC LIMIT 1",
            'ii', $studentId, $quizId
        );
    }

    public function getStudentAttempts(int $studentId, int $quizId): array {
        return $this->db->fetchAll(
            "SELECT * FROM quiz_attempts
             WHERE student_id=? AND quiz_id=?
             ORDER BY attempted_at DESC",
            'ii', $studentId, $quizId
        );
    }

    public function getAttemptDetails(int $attemptId): ?array {
        return $this->db->fetchOne(
            "SELECT a.*, q.title as quiz_title, q.pass_score, q.show_answers, q.allow_review,
             u.username as student_name
             FROM quiz_attempts a
             JOIN quizzes q ON a.quiz_id=q.quiz_id
             JOIN users u ON a.student_id=u.user_id
             WHERE a.attempt_id=? LIMIT 1",
            'i', $attemptId
        );
    }

    /**
     * Atomic: saves attempt + all answer details in one transaction.
     */
    public function saveAttemptWithDetails(array $data, array $details): int|false {
        return $this->db->transaction(function() use ($data, $details) {
            // passed يُحقن كـ literal TRUE/FALSE — PostgreSQL BOOLEAN لا يقبل 1/0 من PDO::PARAM_INT
            $passedLiteral = ($data['passed'] ? 'TRUE' : 'FALSE');
            $stmt = $this->db->query(
                "INSERT INTO quiz_attempts
                 (student_id, quiz_id, answers_json, score, max_score, percentage, passed, time_taken_min, started_at, submitted_at)
                 VALUES (?,?,?,?,?,?,{$passedLiteral},?,?,NOW())
                 RETURNING attempt_id",
                'iisiiiis',
                $data['student_id'],
                $data['quiz_id'],
                $data['answers_json'],
                $data['score'],
                $data['max_score'],
                $data['percentage'],
                $data['time_taken_min'] ?? 0,
                $data['started_at']     ?? date('Y-m-d H:i:s')
            );
            $row       = $stmt instanceof \PDOStatement ? $stmt->fetch() : null;
            $attemptId = $row ? (int)$row['attempt_id'] : 0;
            if (!$attemptId) throw new RuntimeException('Failed to insert quiz_attempt');

            foreach ($details as $d) {
                $this->db->query(
                    "INSERT INTO quiz_answer_details
                     (attempt_id, question_id, student_answer, is_correct, points_earned, time_spent_sec)
                     VALUES (?,?,?,?,?,?)
                     ON CONFLICT (attempt_id, question_id) DO NOTHING",
                    'iisiii',
                    $attemptId,
                    (int)$d['question_id'],
                    $d['student_answer'] ?? null,
                    $d['is_correct'] ? 1 : 0,
                    (int)($d['points_earned']  ?? 0),
                    (int)($d['time_spent_sec'] ?? 0)
                );
            }
            return $attemptId;
        });
    }

    public function saveAttempt(array $data): int|false {
        $passedLiteral = ($data['passed'] ? 'TRUE' : 'FALSE');
        return $this->db->insert(
            "INSERT INTO quiz_attempts
             (student_id, quiz_id, answers_json, score, max_score, percentage, passed, time_taken_min, started_at, submitted_at)
             VALUES (?,?,?,?,?,?,{$passedLiteral},?,?,NOW())",
            'iisiiiis',
            $data['student_id'],
            $data['quiz_id'],
            $data['answers_json'],
            $data['score'],
            $data['max_score'],
            $data['percentage'],
            $data['time_taken_min'] ?? 0,
            $data['started_at']     ?? date('Y-m-d H:i:s')
        );
    }

    public function saveAnswerDetails(int $attemptId, array $details): void {
        foreach ($details as $d) {
            $isCorrect = ($d['is_correct'] ? 'TRUE' : 'FALSE');
            $this->db->query(
                "INSERT INTO quiz_answer_details
                 (attempt_id, question_id, student_answer, is_correct, points_earned, time_spent_sec)
                 VALUES (?,?,?,{$isCorrect},?,?)
                 ON CONFLICT (attempt_id, question_id) DO NOTHING",
                'iisii',
                $attemptId,
                (int)$d['question_id'],
                $d['student_answer'] ?? null,
                (int)($d['points_earned']  ?? 0),
                (int)($d['time_spent_sec'] ?? 0)
            );
        }
    }

    // ---- Reports ----

    public function buildReport(int $quizId): array {
        $attempts = $this->db->fetchAll(
            "SELECT a.*, u.username
             FROM quiz_attempts a
             JOIN users u ON a.student_id=u.user_id
             WHERE a.quiz_id=? ORDER BY a.attempted_at DESC",
            'i', $quizId
        );

        $total  = count($attempts);
        $passed = count(array_filter($attempts, fn($a) => $a['passed']));
        $scores = array_column($attempts, 'percentage');

        $questionStats = $this->db->fetchAll(
            "SELECT qd.question_id, qq.question_text,
             COUNT(*) as total_answers,
             SUM(qd.is_correct) as correct_answers,
             ROUND(SUM(qd.is_correct)/COUNT(*)*100,1) as success_rate
             FROM quiz_answer_details qd
             JOIN quiz_questions qq ON qd.question_id=qq.question_id
             JOIN quiz_attempts qa ON qd.attempt_id=qa.attempt_id
             WHERE qa.quiz_id=?
             GROUP BY qd.question_id ORDER BY success_rate ASC",
            'i', $quizId
        );

        $report = [
            'total_attempts' => $total,
            'passed'         => $passed,
            'failed'         => $total - $passed,
            'pass_rate'      => $total > 0 ? round($passed / $total * 100, 1) : 0,
            'avg_score'      => $total > 0 ? round(array_sum($scores) / $total, 1) : 0,
            'max_score'      => $total > 0 ? max($scores) : 0,
            'min_score'      => $total > 0 ? min($scores) : 0,
            'question_stats' => $questionStats,
            'attempts'       => $attempts,
        ];

        // حفظ التقرير
        $this->db->query(
            "INSERT INTO quiz_reports (quiz_id, total_attempts, avg_score, pass_rate, report_json)
             VALUES (?,?,?,?,?)
             ON CONFLICT (quiz_id) DO UPDATE SET
             generated_at=NOW(),
             total_attempts=EXCLUDED.total_attempts,
             avg_score=EXCLUDED.avg_score,
             pass_rate=EXCLUDED.pass_rate,
             report_json=EXCLUDED.report_json",
            'iiids', $quizId, $total,
            $report['avg_score'], $report['pass_rate'],
            json_encode($report, JSON_UNESCAPED_UNICODE)
        );

        return $report;
    }
}
