<?php
use Ruya\Tenant\TenantContext;
// =====================================================
// app/Controllers/CourseDetailController.php
//
// استخرج المنطق الكامل من views/pages/course_detail.php
// لتطبيق Strangler Fig Pattern وإنهاء ازدواجية المسارات.
//
// المسار القديم (routes.php):
//   require RUYA_ROOT . '/views/pages/course_detail.php';
// المسار الجديد:
//   (new CourseDetailController())->index();
// =====================================================
require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../Models/CourseModel.php';
require_once __DIR__ . '/../Services/CourseService.php';

class CourseDetailController extends BaseController
{
    private Database                          $db;
    private CourseModel                       $courses;
    private \Ruya\App\Services\CourseService  $courseService;
    private int                               $uid;
    private int                               $roleId;

    public function __construct()
    {
        $this->db            = Database::getInstance();
        $this->courses       = new CourseModel();
        $this->courseService = new \Ruya\App\Services\CourseService($this->courses, $this->db);
        $this->uid           = (int)($_SESSION['user_id'] ?? 0);
        $this->roleId        = (int)($_SESSION['role_id'] ?? 0);
    }

    // ─── Router entry point ──────────────────────────

    public function index(array $params = []): void
    {
        Auth::require();

        $courseId = (int)($_GET['id']     ?? 0);
        $lessonId = (int)($_GET['lesson'] ?? 0);

        if (!$courseId) {
            $this->redirect('/');
        }

        // ── بيانات الكورس ────────────────────────────
        $tenantId = TenantContext::id();
        $isStudent = $this->roleId === ROLE_STUDENT;
        $tenantSql = $tenantId !== null
            ? ($isStudent
                ? ' AND (c.institution_id=? OR (c.institution_id IS NULL AND c.is_published=TRUE))'
                : ' AND c.institution_id=?')
            : '';
        $courseParams = $tenantId !== null ? [$courseId, $tenantId] : [$courseId];
        $courseTypes = $tenantId !== null ? 'ii' : 'i';
        $course = $this->db->fetchOne(
            "SELECT c.*, u.username as instructor_name,
                    u.bio as instructor_bio,
                    u.avatar_url as instructor_avatar,
                    c.cached_enroll_count as enroll_count,
                    c.cached_lesson_count as lesson_count
             FROM courses c
             JOIN users u ON c.instructor_id = u.user_id
             WHERE c.course_id = ? AND c.deleted_at IS NULL{$tenantSql}
             LIMIT 1",
            $courseTypes, ...$courseParams
        );

        if (!$course) {
            $this->redirect('/');
        }

        $isOwnerOrAdmin = Gate::hasRole(ROLE_OWNER, ROLE_ADMIN);
        $isInstructor   = ((int)$course['instructor_id'] === $this->uid);

        // إخفاء الكورس غير المنشور عن غير المخوّلين
        if (!$course['is_published'] && !$isOwnerOrAdmin && !$isInstructor) {
            $this->redirect('/');
        }

        // ── حالة التسجيل ─────────────────────────────
        $isEnrolled = ($isOwnerOrAdmin || $isInstructor)
            ? true
            : (bool)$this->db->fetchOne(
                "SELECT enrollment_id FROM enrollments
                 WHERE student_id=? AND course_id=? LIMIT 1",
                'ii', $this->uid, $courseId
            );

        // ── معالجة POST ──────────────────────────────
        [$msgType, $msgText] = $this->handlePost($courseId, $lessonId, $course, $isEnrolled);

        // إعادة تحميل isEnrolled بعد احتمال التسجيل
        if ($msgType === 'success' && str_contains($msgText, 'تسجيل')) {
            $isEnrolled = true;
        }

        // ── وحدات الكورس والدروس ──────────────────────
        $sections = $this->db->fetchAll(
            "SELECT * FROM course_sections WHERE course_id=? ORDER BY sort_order",
            'i', $courseId
        );

        $allLessons = $this->db->fetchAll(
            "SELECT l.*,
             (SELECT completed FROM lesson_progress
              WHERE student_id=? AND lesson_id=l.lesson_id) as completed
             FROM lessons l
             WHERE l.course_id=? AND l.deleted_at IS NULL
             ORDER BY l.sort_order",
            'ii', $this->uid, $courseId
        );

        // تنظيم الدروس في وحداتها
        $lessonsBySection = [];
        $noSectionLessons = [];
        foreach ($allLessons as $l) {
            if ($l['section_id']) {
                $lessonsBySection[$l['section_id']][] = $l;
            } else {
                $noSectionLessons[] = $l;
            }
        }

        // ── الدرس الحالي ─────────────────────────────
        $currentLesson = null;
        if ($lessonId && $isEnrolled) {
            $currentLesson = $this->db->fetchOne(
                "SELECT * FROM lessons WHERE lesson_id=? AND course_id=? AND deleted_at IS NULL LIMIT 1",
                'ii', $lessonId, $courseId
            );
        }
        if (!$currentLesson && $isEnrolled && !empty($allLessons)) {
            $currentLesson = $allLessons[0];
            $lessonId      = $currentLesson['lesson_id'];
        }

        // ── إحصاءات التقدم ───────────────────────────
        $totalLessons   = count($allLessons);
        $completedCount = 0;
        if ($isEnrolled && $totalLessons > 0) {
            $completedCount = $this->db->count(
                "SELECT COUNT(*) c
                 FROM lesson_progress lp
                 JOIN lessons l ON lp.lesson_id = l.lesson_id
                 WHERE lp.student_id=? AND l.course_id=? AND lp.completed=TRUE",
                'ii', $this->uid, $courseId
            );
        }
        $progressPct = $totalLessons > 0
            ? (int)round($completedCount / $totalLessons * 100)
            : 0;

        // ── اختبار الدرس الحالي ──────────────────────
        $currentQuiz = null;
        $quizResult  = $_SESSION['quiz_result'] ?? null;
        unset($_SESSION['quiz_result']);

        if ($currentLesson && $currentLesson['type'] === 'quiz') {
            $currentQuiz = $this->db->fetchOne(
                "SELECT * FROM quizzes WHERE lesson_id=? LIMIT 1",
                'i', $currentLesson['lesson_id']
            );
            if ($currentQuiz) {
                $currentQuiz['questions'] = $this->db->fetchAll(
                    "SELECT * FROM quiz_questions WHERE quiz_id=? ORDER BY sort_order",
                    'i', $currentQuiz['quiz_id']
                );
            }
        }

        $typeIcons  = [
            'video'      => '🎬',
            'audio'      => '🎵',
            'reading'    => '📖',
            'file'       => '📎',
            'quiz'       => '📝',
            'assignment' => '✏️',
            'live'       => '🔴',
        ];
        $notifCount = \Ruya\Core\Notify::unreadCount($this->uid);

        // ── تسليم للـ View ───────────────────────────
        require RUYA_ROOT . '/views/pages/course_detail.php';
    }

    // ─── POST Handler ────────────────────────────────

    /**
     * @return array{0:string, 1:string}  [msgType, msgText]
     */
    private function handlePost(
        int   $courseId,
        int   $lessonId,
        array $course,
        bool  $isEnrolled
    ): array {
        if (!$this->isPost()) return ['', ''];
        $this->verifyCsrf();

        // تسجيل في الكورس
        if (isset($_POST['enroll'])) {
            return $this->doEnroll($courseId, $course);
        }

        // تعليم درس كمكتمل
        if (isset($_POST['mark_complete']) && $isEnrolled) {
            return $this->doMarkComplete($lessonId);
        }

        // إرسال إجابات اختبار (quiz داخل course_detail)
        if (isset($_POST['submit_quiz']) && $isEnrolled) {
            return $this->doSubmitQuiz($courseId);
        }

        return ['', ''];
    }

    private function doEnroll(int $courseId, array $course): array
    {
        $result = $this->courseService->enrollStudent($this->uid, $courseId);

        return $result['success']
            ? ['success', $result['message']]
            : ['error',   $result['message']];
    }

    private function doMarkComplete(int $lessonId): array
    {
        if (!$lessonId) return ['error', 'معرّف الدرس مطلوب'];

        $this->db->query(
            "INSERT INTO lesson_progress (student_id, lesson_id, completed, completed_at)
             VALUES (?,?,TRUE,NOW())
             ON CONFLICT (student_id, lesson_id)
             DO UPDATE SET completed=TRUE, completed_at=NOW()",
            'ii', $this->uid, $lessonId
        );

        \Ruya\Core\EventDispatcher::dispatch('lesson.completed', [
            'student_id' => $this->uid,
            'lesson_id'  => $lessonId,
        ]);

        return ['success', '✅ تم تعليم الدرس كمكتمل'];
    }

    private function doSubmitQuiz(int $courseId): array
    {
        $quizId    = $this->postInt('quiz_id');
        $answers   = $_POST['answers'] ?? [];
        $startedAt = $this->postStr('started_at', 30);

        $quiz = $this->db->fetchOne(
            "SELECT q.*, c.instructor_id
             FROM quizzes q
             JOIN courses c ON q.course_id = c.course_id
             WHERE q.quiz_id = ? AND q.is_published = TRUE AND q.course_id = ?
             LIMIT 1",
            'ii', $quizId, $courseId
        );

        if (!$quiz) {
            return ['error', 'الاختبار غير متاح'];
        }

        $questions = $this->db->fetchAll(
            "SELECT * FROM quiz_questions WHERE quiz_id=? ORDER BY sort_order",
            'i', $quizId
        );

        if (empty($questions)) {
            return ['error', 'لا توجد أسئلة في هذا الاختبار'];
        }

        // ── Auto-Correction ──────────────────────────
        $totalScore  = 0;
        $maxScore    = 0;
        $answerLog   = [];

        foreach ($questions as $q) {
            $qid        = $q['question_id'];
            $studentAns = (string)($answers[$qid] ?? '');
            $correct    = (string)$q['correct_answer'];
            $isCorrect  = ($studentAns === $correct);
            $earned     = $isCorrect ? (int)$q['points'] : 0;

            $maxScore   += (int)$q['points'];
            $totalScore += $earned;

            $answerLog[$qid] = [
                'answer'  => $studentAns,
                'correct' => $isCorrect,
            ];
        }

        $pct    = $maxScore > 0 ? round($totalScore / $maxScore * 100, 2) : 0;
        $passed = $pct >= (int)$quiz['pass_score'];

        // حفظ المحاولة
        $passedLiteral = $passed ? 'TRUE' : 'FALSE';
        $stmtAttempt   = $this->db->query(
            "INSERT INTO quiz_attempts
                (student_id, quiz_id, answers_json, score, max_score, percentage, passed)
             VALUES (?,?,?,?,?,?,{$passedLiteral})
             RETURNING attempt_id",
            'iisiid',
            $this->uid, $quizId,
            json_encode($answerLog, JSON_UNESCAPED_UNICODE),
            $totalScore, $maxScore, $pct
        );

        $attemptId = ($stmtAttempt instanceof \PDOStatement)
            ? (int)$stmtAttempt->fetchColumn()
            : 0;

        $_SESSION['quiz_result'] = [
            'score'   => $totalScore,
            'max'     => $maxScore,
            'pct'     => $pct,
            'passed'  => $passed,
            'answers' => $answerLog,
        ];

        // إطلاق الحدث — الـ listeners يتولّى الإشعار والـ audit
        \Ruya\Core\EventDispatcher::dispatch('exam.submitted', [
            'student_id' => $this->uid,
            'quiz_id'    => $quizId,
            'attempt_id' => $attemptId,
            'percentage' => $pct,
            'passed'     => $passed,
        ]);

        $status = $passed ? '🎉 أحسنت! اجتزت الاختبار' : '💪 لم تنجح في الاختبار، حاول مرة أخرى';
        return [$passed ? 'success' : 'warning', $status];
    }
}
