<?php
// =====================================================
// app/Controllers/ExamPageController.php
//
// استخرج المنطق من views/pages/exam.php
// لإنهاء ازدواجية المسارات في routes.php.
//
// المسار القديم:
//   fn($p) => require RUYA_ROOT . '/views/pages/exam.php'
// المسار الجديد:
//   [ExamPageController::class, 'index']
// =====================================================
require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../Models/ExamModel.php';
require_once __DIR__ . '/ExamController.php';

class ExamPageController extends BaseController
{
    private Database        $db;
    private ExamController  $examCtrl;
    private int             $uid;

    public function __construct()
    {
        $this->db       = Database::getInstance();
        $this->examCtrl = new ExamController();
        $this->uid      = (int)($_SESSION['user_id'] ?? 0);
    }

    // ─── Router entry point ──────────────────────────

    public function index(array $params = []): void
    {
        Auth::require();

        $quizId = Security::sanitizeInt($_GET['quiz_id'] ?? $params['id'] ?? 0);
        $view   = Security::sanitizeString($_GET['view'] ?? 'take', 20); // take|result|report

        // ── معالجة POST أولاً ────────────────────────
        $result  = $this->examCtrl->handle();
        $msgType = $result['type'] ?? '';
        $msgText = $result['text'] ?? '';

        // ── بيانات الامتحان ───────────────────────────
        $quiz = $this->examCtrl->getQuizWithQuestions($quizId);
        if (!$quiz) {
            $this->redirect('/');
        }

        // ── منع الطالب من الدخول إذا استنفد المحاولات ─
        $attemptsUsed = 0;
        $canTake      = true;
        if (Gate::hasRole(ROLE_STUDENT)) {
            $attemptsUsed = count($this->examCtrl->getStudentAttempts($quizId));
            $canTake      = ($quiz['max_attempts'] === 0 || $attemptsUsed < $quiz['max_attempts'])
                            && (bool)$quiz['is_published'];
        }

        // FIX H6: حفظ وقت بدء الامتحان في Session عند تحميل صفحة الامتحان (GET)
        // يُستخدم في submitExam بدلاً من started_at من الـ client (قابل للتزوير)
        if ($canTake && Gate::hasRole(ROLE_STUDENT) && $_SERVER['REQUEST_METHOD'] === 'GET' && $view === 'take') {
            $sessionStartKey = 'exam_start_' . $quizId;
            if (empty($_SESSION[$sessionStartKey])) {
                $_SESSION[$sessionStartKey] = time();
            }
        }

        // ── صفحة النتيجة ─────────────────────────────
        $attemptResult = null;
        if ($view === 'result' && isset($_GET['attempt_id'])) {
            $attemptResult = $this->examCtrl->getAttemptResult((int)$_GET['attempt_id']);
        }

        // ── تقرير المعلم ─────────────────────────────
        $report = null;
        if ($view === 'report' && Gate::hasRole(ROLE_TEACHER, ROLE_ADMIN, ROLE_OWNER)) {
            $report = $this->examCtrl->getReport($quizId);
        }

        $notifCount = \Ruya\Core\Notify::unreadCount($this->uid);

        // ── تسليم للـ View (الـ HTML فقط) ───────────
        require RUYA_ROOT . '/views/pages/exam.php';
    }
}
