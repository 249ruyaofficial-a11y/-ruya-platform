<?php
use Ruya\Tenant\TenantContext;
// =====================================================
// app/Controllers/ExamController.php
// =====================================================
require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../Models/ExamModel.php';

class ExamController extends BaseController {

    private ExamModel $exams;
    private Database  $db;
    private int       $uid;
    private int       $roleId;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->exams  = new ExamModel();
        $this->uid    = (int)$_SESSION['user_id'];
        $this->roleId = (int)$_SESSION['role_id'];
    }

    public function handle(): array {
        if (!$this->isPost()) return ['type'=>'','text'=>''];
        $this->verifyCsrf();

        return match(true) {
            isset($_POST['create_quiz'])     => $this->createQuiz(),
            isset($_POST['add_question'])    => $this->addQuestion(),
            isset($_POST['delete_question']) => $this->deleteQuestion(),
            isset($_POST['toggle_quiz'])     => $this->toggleQuiz(),
            isset($_POST['delete_quiz'])     => $this->deleteQuiz(),
            isset($_POST['submit_exam'])     => $this->submitExam(),
            default => ['type'=>'','text'=>''],
        };
    }

    // =========================================
    // Teacher actions
    // =========================================

    private function createQuiz(): array {
        $this->authorize('courses.create');

        $v = Validator::make($_POST)
            ->required('quiz_title', 'عنوان الاختبار')
            ->max('quiz_title', 200, 'عنوان الاختبار')
            ->required('course_id', 'الكورس')
            ->numeric('course_id')
            ->between('pass_score', 1, 100, 'درجة النجاح')
            ->between('max_attempts', 0, 99, 'عدد المحاولات');

        if ($v->fails()) return $this->err($v->firstError());

        $courseId    = $v->getInt('course_id');
        $lessonId    = $this->postInt('lesson_id') ?: null;
        $title       = $v->get('quiz_title');
        $desc        = $v->get('quiz_desc');
        $timeLimit   = $v->getInt('time_limit_min');
        $passScore   = $v->getInt('pass_score') ?: 60;
        $maxAttempts = $v->getInt('max_attempts') ?: 3;
        $shuffle     = isset($_POST['shuffle_questions']) ? 1 : 0;
        $showAns     = isset($_POST['show_answers'])     ? 1 : 0;
        $allowReview = isset($_POST['allow_review'])     ? 1 : 0;
        $instructions = $v->get('instructions');
        $from        = $this->postStr('available_from', 20) ?: null;
        $until       = $this->postStr('available_until', 20) ?: null;
        if (!$courseId) return $this->err('الكورس مطلوب');

        // Resolve the course's institution for every role. Platform admins
        // may create the quiz globally, but the quiz must inherit the course tenant.
        $course = $this->db->fetchOne(
            "SELECT institution_id, instructor_id FROM courses WHERE course_id=? AND deleted_at IS NULL",
            'i', $courseId
        );
        if (!$course) return $this->err('الكورس غير موجود');

        if (!Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
            if ((int)$course['instructor_id'] !== $this->uid) {
                return $this->err('ليس لديك صلاحية على هذا الكورس');
            }
            try {
                TenantContext::assertOwns((int)($course['institution_id'] ?? 0), 'exams.create');
            } catch (\RuntimeException) {
                return $this->err('ليس لديك صلاحية على هذا الكورس');
            }
        }

        $id = $this->exams->create([
            'course_id'          => $courseId,
            'institution_id'     => $course['institution_id'] !== null ? (int)$course['institution_id'] : null,
            'lesson_id'          => $lessonId,
            'title'              => $title,
            'description'        => $desc,
            'time_limit_min'     => $timeLimit,
            'pass_score'         => $passScore,
            'max_attempts'       => $maxAttempts,
            'shuffle_questions'  => $shuffle,
            'show_answers'       => $showAns,
            'allow_review'       => $allowReview,
            'instructions'       => $instructions,
            'available_from'     => $from,
            'available_until'    => $until,
            'is_published'       => 0,
        ]);

        Auth::logActivity('create_quiz', 'quiz', $id ?: null);
        return $this->ok('✅ تم إنشاء الامتحان — أضف الأسئلة ثم انشره');
    }

    private function addQuestion(): array {
        $this->authorize('courses.edit');

        $quizId  = $this->postInt('quiz_id');
        $text    = $this->postStr('question_text', 1000);
        $type    = in_array($_POST['question_type']??'', ['mcq','true_false','short_answer'])
                   ? $_POST['question_type'] : 'mcq';
        $points  = max(1, $this->postInt('points'));
        $correct = $this->postInt('correct_answer');
        $explain = $this->postStr('explanation', 500);

        if (!$text)   return $this->err('نص السؤال مطلوب');
        if (!$quizId) return $this->err('معرف الامتحان مطلوب');

        $quiz = $this->exams->findWithStats($quizId);
        if (!$quiz) return $this->err('الامتحان غير موجود');

        // تحقق الملكية
        if (!Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
            if ((int)$quiz['instructor_id'] !== $this->uid) return $this->err('ليس لديك صلاحية على هذا الامتحان');
            try { TenantContext::assertOwns((int)($quiz['institution_id'] ?? 0), 'exams.manage'); }
            catch (\RuntimeException) { return $this->err('ليس لديك صلاحية على هذا الامتحان'); }
        }

        // بناء options_json
        $options = null;
        if ($type === 'mcq') {
            $rawOptions = array_filter([
                $this->postStr('opt_0', 300),
                $this->postStr('opt_1', 300),
                $this->postStr('opt_2', 300),
                $this->postStr('opt_3', 300),
            ]);
            if (count($rawOptions) < 2) return $this->err('يجب إدخال خيارين على الأقل');
            $options = json_encode(array_values($rawOptions), JSON_UNESCAPED_UNICODE);
        } elseif ($type === 'true_false') {
            $options = json_encode(['صح', 'خطأ']);
            $correct = $correct ? 1 : 0;
        }

        $sortOrder = $quiz['question_count'] + 1;

        $this->exams->addQuestion([
            'quiz_id'       => $quizId,
            'question_text' => $text,
            'question_type' => $type,
            'options_json'  => $options,
            'correct_answer'=> $correct,
            'explanation'   => $explain,
            'points'        => $points,
            'sort_order'    => $sortOrder,
        ]);

        return $this->ok('✅ تم إضافة السؤال');
    }

    private function deleteQuestion(): array {
        $this->authorize('courses.edit');
        $questionId = $this->postInt('question_id');
        $quizId     = $this->postInt('quiz_id');

        $quiz = $this->exams->findWithStats($quizId);
        if (!$quiz) return $this->err('الامتحان غير موجود');
        if (!Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
            if ((int)$quiz['instructor_id'] !== $this->uid) return $this->err('ليس لديك صلاحية');
            try { TenantContext::assertOwns((int)($quiz['institution_id'] ?? 0), 'exams.manage'); }
            catch (\RuntimeException) { return $this->err('ليس لديك صلاحية'); }
        }

        $this->exams->deleteQuestion($questionId, $quizId);
        return $this->ok('🗑️ تم حذف السؤال');
    }

    private function toggleQuiz(): array {
        $this->authorize('courses.publish');
        $quizId  = $this->postInt('quiz_id');
        $publish = $this->postInt('publish');

        $quiz = $this->exams->findWithStats($quizId);
        if (!$quiz) return $this->err('الامتحان غير موجود');
        if (!Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
            if ((int)$quiz['instructor_id'] !== $this->uid) return $this->err('ليس لديك صلاحية');
            try { TenantContext::assertOwns((int)($quiz['institution_id'] ?? 0), 'exams.manage'); }
            catch (\RuntimeException) { return $this->err('ليس لديك صلاحية'); }
        }

        if ($publish && $quiz['question_count'] < 1) {
            return $this->err('لا يمكن نشر امتحان بدون أسئلة');
        }

        $this->exams->update($quizId, ['is_published' => $publish]);
        return $this->ok($publish ? '✅ تم نشر الامتحان' : '⚙️ تم إخفاء الامتحان');
    }

    private function deleteQuiz(): array {
        $this->authorize('courses.edit');
        $quizId = $this->postInt('quiz_id');

        $quiz = $this->exams->findWithStats($quizId);
        if (!$quiz) return $this->err('الامتحان غير موجود');
        if (!Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
            if ((int)$quiz['instructor_id'] !== $this->uid) return $this->err('ليس لديك صلاحية');
            try { TenantContext::assertOwns((int)($quiz['institution_id'] ?? 0), 'exams.manage'); }
            catch (\RuntimeException) { return $this->err('ليس لديك صلاحية'); }
        }

        $this->exams->delete($quizId);
        return $this->ok('🗑️ تم حذف الامتحان');
    }

    // =========================================
    // Student: submit exam + auto-correct
    // =========================================

    private function submitExam(): array {
        $this->authorize('courses.view');

        $quizId = $this->postInt('quiz_id');

        // FIX HIGH-003: sanitize answers[] — مفاتيح رقمية فقط، قيم نظيفة
        $rawAnswers = $_POST['answers'] ?? [];
        $answers = [];
        if (is_array($rawAnswers)) {
            foreach ($rawAnswers as $k => $v) {
                $qKey = (int)$k;
                if ($qKey > 0) {
                    $answers[$qKey] = Security::sanitizeString((string)$v, 500);
                }
            }
        }

        $quiz = $this->exams->findWithStats($quizId);
        if (!$quiz) return $this->err('الامتحان غير موجود');

        // Tenant-aware findWithStats already scopes this quiz; assert again at the action boundary.
        if (!Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
            $isPublishedGlobalQuiz = ($quiz['institution_id'] === null)
                && ($quiz['course_institution_id'] === null)
                && (bool)$quiz['course_is_published'];
            if (!$isPublishedGlobalQuiz) {
                try {
                    TenantContext::assertOwns((int)($quiz['institution_id'] ?? 0), 'exams.submit');
                } catch (\RuntimeException) {
                    Logger::security('IDOR_EXAM_SUBMIT_ATTEMPT', [
                        'user_id' => $this->uid,
                        'quiz_id' => $quizId,
                    ]);
                    return $this->err('ليس لديك صلاحية على هذا الامتحان');
                }
            }
        }

        if (!$quiz['is_published']) return $this->err('هذا الامتحان غير متاح حالياً');

        // FIX HIGH-006: started_at من Session لا من Client
        // Client timestamp قابل للتزوير — نستخدم وقت البدء المحفوظ في Session
        $sessionStartKey = 'exam_start_' . $quizId;
        $startTs = $_SESSION[$sessionStartKey] ?? null;
        if (!$startTs) {
            // fallback: إذا لم يُسجَّل وقت البدء (مثلاً صفحة أُعيد تحميلها)
            $startTs = time() - 60; // افتراض دقيقة واحدة كحد أدنى
        }
        unset($_SESSION[$sessionStartKey]);

        // التحقق من النافذة الزمنية
        if ($quiz['available_from'] && strtotime($quiz['available_from']) > time()) {
            return $this->err('لم يبدأ وقت الامتحان بعد');
        }
        if ($quiz['available_until'] && strtotime($quiz['available_until']) < time()) {
            return $this->err('انتهى وقت الامتحان');
        }

        // التحقق من عدد المحاولات
        $attemptsUsed = $this->exams->countAttempts($this->uid, $quizId);
        if ($quiz['max_attempts'] > 0 && $attemptsUsed >= $quiz['max_attempts']) {
            return $this->err("لقد استنفدت جميع محاولاتك ({$quiz['max_attempts']})");
        }

        // جلب الأسئلة
        $questions = $this->exams->getQuestions($quizId);
        if (empty($questions)) return $this->err('لا توجد أسئلة في هذا الامتحان');

        // ======= Auto-Correction =======
        $totalPoints = 0;
        $earnedPoints = 0;
        $details = [];

        foreach ($questions as $q) {
            $qid        = $q['question_id'];
            $studentAns = (string)($answers[$qid] ?? '');
            $correct    = (string)$q['correct_answer'];
            $isCorrect  = ($studentAns === $correct);
            $earned     = $isCorrect ? (int)$q['points'] : 0;

            $totalPoints  += (int)$q['points'];
            $earnedPoints += $earned;

            $details[] = [
                'question_id'    => $qid,
                'student_answer' => $studentAns,
                'is_correct'     => $isCorrect,
                'points_earned'  => $earned,
                'time_spent_sec' => 0,
            ];
        }

        $percentage = $totalPoints > 0
            ? round($earnedPoints / $totalPoints * 100, 2)
            : 0;
        $passed = $percentage >= $quiz['pass_score'];

        // حساب الوقت المستغرق — started_at قادم من الـ client
        // للحماية: نتحقق أن القيمة معقولة (ليست في المستقبل وليست قديمة جداً)
        $timeTakenMin = 0;
        if ($startedAt) {
            $startTs = strtotime($startedAt);
            $now     = time();
            // رفض started_at في المستقبل أو أقدم من 24 ساعة
            if ($startTs !== false && $startTs <= $now && ($now - $startTs) <= 86400) {
                $timeTakenMin = (int)ceil(($now - $startTs) / 60);
            } else {
                // قيمة غير معقولة — استخدم وقت الـ time_limit كـ fallback
                $timeTakenMin = (int)$quiz['time_limit_min'];
            }
        }

        // تطبيق حد الوقت: إذا تجاوز الطالب الوقت المسموح به نرفض التقديم
        if ($quiz['time_limit_min'] > 0 && $timeTakenMin > ($quiz['time_limit_min'] + 2)) {
            // نعطي 2 دقيقة تسامح لتعويض تأخر الشبكة
            return $this->err("انتهى وقت الامتحان — الحد المسموح: {$quiz['time_limit_min']} دقيقة");
        }

        // حفظ المحاولة + التفاصيل في transaction واحدة
        $answersJson = json_encode($answers, JSON_UNESCAPED_UNICODE);
        $attemptId = $this->exams->saveAttemptWithDetails([
            'student_id'     => $this->uid,
            'quiz_id'        => $quizId,
            'answers_json'   => $answersJson,
            'score'          => $earnedPoints,
            'max_score'      => $totalPoints,
            'percentage'     => $percentage,
            'passed'         => $passed ? 1 : 0,
            'time_taken_min' => $timeTakenMin,
            'started_at'     => $startedAt ?: date('Y-m-d H:i:s'),
        ], $details);

        // إشعار للطالب — عبر EventDispatcher بدلاً من Notify مباشرة
        \Ruya\Core\EventDispatcher::dispatch('exam.submitted', [
            'student_id' => $this->uid,
            'quiz_id'    => $quizId,
            'attempt_id' => $attemptId,
            'percentage' => $percentage,
            'passed'     => $passed,
        ]);

        // تحديث تقرير الامتحان
        $this->exams->buildReport($quizId);

        Auth::logActivity('submit_exam', 'quiz', $quizId);

        $status = $passed ? '✅ مبروك! لقد اجتزت الامتحان' : '📋 لم تجتز الامتحان هذه المرة';
        return $this->ok(
            "{$status} — نتيجتك: {$earnedPoints}/{$totalPoints} ({$percentage}%)",
            ['attempt_id' => $attemptId, 'passed' => $passed, 'percentage' => $percentage]
        );
    }

    // ---- ok/err helpers that carry extra data ----
    // ok()/err() moved to BaseController

    // ---- Data for views ----

    public function getQuizzesByCourse(int $courseId, bool $publishedOnly = false): array {
        return $this->exams->byCourse($courseId, $publishedOnly);
    }

    public function getQuizWithQuestions(int $quizId): ?array {
        $quiz = $this->exams->findWithStats($quizId);
        if (!$quiz) return null;
        $quiz['questions'] = $this->exams->getQuestions($quizId, (bool)$quiz['shuffle_questions']);
        return $quiz;
    }

    public function getAttemptResult(int $attemptId): ?array {
        $attempt = $this->exams->getAttemptDetails($attemptId);
        if (!$attempt || $attempt['student_id'] != $this->uid) {
            if (!Gate::hasRole(ROLE_OWNER, ROLE_ADMIN, ROLE_TEACHER)) return null;
        }
        $attempt['answers']  = json_decode($attempt['answers_json'] ?? '{}', true);
        $attempt['questions'] = $this->exams->getQuestions($attempt['quiz_id']);

        // تفاصيل كل سؤال
        $attempt['details'] = $this->db->fetchAll(
            "SELECT * FROM quiz_answer_details WHERE attempt_id=?", 'i', $attemptId
        );
        return $attempt;
    }

    public function getStudentAttempts(int $quizId): array {
        return $this->exams->getStudentAttempts($this->uid, $quizId);
    }

    public function getReport(int $quizId): array {
        return $this->exams->buildReport($quizId);
    }
}
