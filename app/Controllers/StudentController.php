<?php
use Ruya\Tenant\TenantContext;
// =====================================================
// app/Controllers/StudentController.php
// =====================================================
require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../Models/CourseModel.php';
require_once __DIR__ . '/../Services/CourseService.php';

class StudentController extends BaseController {

    private CourseModel                       $courses;
    private Database                          $db;
    private int                               $uid;
    private \Ruya\App\Services\CourseService  $courseService;

    public function __construct() {
        $this->db            = Database::getInstance();
        $this->courses       = new CourseModel();
        $this->uid           = (int)$_SESSION['user_id'];
        $this->courseService = new \Ruya\App\Services\CourseService($this->courses, $this->db);
    }


    /**
     * index() — Router entry point (Strangler Fig ✓)
     */
    public function index(array $params = []): void
    {
        $uid        = (int)$_SESSION['user_id'];
        $active_tab = \Ruya\Core\Security::sanitizeString($_GET['tab'] ?? 'my_courses', 50);
        $result     = $this->handle();
        $msgType    = $result['type'];
        $msgText    = $result['text'];
        $myCourses      = $this->getMyCourses();
        $stats          = $this->getStats($myCourses);
        $allCourses     = $active_tab === 'explore'       ? $this->getAvailableCourses() : [];
        $quizAttempts   = $active_tab === 'quizzes'       ? $this->getTabData('quizzes',      $uid) : [];
        $myGrades       = $active_tab === 'grades'        ? $this->getTabData('grades',        $uid) : [];
        $myRequests     = $active_tab === 'requests'      ? $this->getTabData('requests',      $uid) : [];
        $announcements  = $active_tab === 'announcements' ? $this->getTabData('announcements', $uid) : [];
        $myInstitutions = $this->getMyInstitutions($uid);
        $notifCount     = \Ruya\Core\Notify::unreadCount($uid);
        $certs          = $active_tab === 'certificates'  ? $this->getCertificates($uid) : [];
        require RUYA_ROOT . '/views/pages/student.php';
    }

        public function handle(): array {
        if (!$this->isPost()) return ['type' => '', 'text' => ''];
        $this->verifyCsrf();

        return match(true) {
            isset($_POST['submit_request']) => $this->submitRequest(),
            isset($_POST['submit_receipt']) => $this->submitReceipt(),
            isset($_POST['enroll_course'])  => $this->enrollCourse(),
            default => ['type' => '', 'text' => ''],
        };
    }

    private function submitRequest(): array {
        $this->authorize('requests.create');
        $allowed = ['medical_excuse','certificate','transcript','other'];
        $type    = in_array($_POST['req_type'] ?? '', $allowed) ? $_POST['req_type'] : 'other';
        $title   = $this->postStr('req_title', 200);
        $desc    = $this->postStr('req_desc', 1000);
        // v18 CRITICAL FIX: كانت institution_id تُؤخَذ من POST مباشرة —
        // ثغرة حقن مؤسسة عشوائية (نفس فئة ثغرة ParentController).
        $instId  = TenantContext::require();

        // insert() يُضيف RETURNING request_id تلقائياً
        $this->db->insert(
            "INSERT INTO student_requests (student_id, submitted_by, institution_id, type, title, description)
             VALUES (?,?,?,?,?,?)",
            'iiisss', $this->uid, $this->uid, $instId, $type, $title, $desc
        );

        return $this->ok('📋 تم تقديم طلبك بنجاح');
    }

    private function submitReceipt(): array {
        $this->authorize('receipts.create');

        // Rate limiting على رفع الإيصالات — منع spam
        $rlKey = RateLimiter::buildEndpointKey('upload', (string)$this->uid);
        $rl    = RateLimiter::check($rlKey, 'upload');
        if ($rl['locked']) {
            $mins = ceil($rl['retry'] / 60);
            return $this->err("محاولات كثيرة. حاول بعد {$mins} دقيقة.");
        }

        $amount = $this->postFloat('amount');
        $desc   = $this->postStr('description', 500);
        // v18 CRITICAL FIX: نفس ثغرة submitRequest() أعلاه.
        $instId = TenantContext::require();

        if ($amount <= 0) return $this->err('المبلغ يجب أن يكون أكبر من صفر');

        // insert() يُضيف RETURNING receipt_id تلقائياً
        $this->db->insert(
            "INSERT INTO payment_receipts (student_id, institution_id, uploaded_by, amount, description, status)
             VALUES (?,?,?,?,?,'pending')",
            'iiids', $this->uid, $instId, $this->uid, $amount, $desc
        );

        return $this->ok('💳 تم رفع الإيصال بنجاح');
    }

    private function enrollCourse(): array {
        $this->authorize('courses.enroll');

        $result = $this->courseService->enrollStudent(
            $this->uid,
            $this->postInt('course_id')
        );

        return $result['success']
            ? $this->ok($result['message'])
            : $this->err($result['message']);
    }

    // ---- Data للـ View ----

    public function getMyCourses(): array {
        return $this->courses->enrolledByStudent($this->uid);
    }

    public function getAvailableCourses(): array {
        return $this->courses->availableForStudent($this->uid);
    }

    public function getStats(array $myCourses): array {
        return [
            'courses'   => count($myCourses),
            'completed' => count(array_filter($myCourses,
                fn($c) => $c['total_lessons'] > 0 && $c['done_lessons'] >= $c['total_lessons']
            )),
            'lessons'   => $this->db->count(
                "SELECT COUNT(*) FROM lesson_progress lp
                 JOIN lessons l ON l.lesson_id=lp.lesson_id
                 JOIN courses c ON c.course_id=l.course_id
                 WHERE lp.student_id=? AND lp.completed=TRUE
                   AND (c.institution_id=? OR c.institution_id IS NULL)",
                'ii', $this->uid, TenantContext::require()
            ),
            'certs'     => $this->db->count(
                "SELECT COUNT(*) FROM certificates cert JOIN courses c ON c.course_id=cert.course_id
                 WHERE cert.student_id=? AND (c.institution_id=? OR c.institution_id IS NULL)",
                'ii', $this->uid, TenantContext::require()
            ),
        ];
    }

    // ---- Helpers ----
    // ok()/err() moved to BaseController

    public function getTabData(string $tab, int $uid): array {
        $db = $this->db;
        return match($tab) {
            'quizzes' => $db->fetchAll(
                "SELECT qa.*, q.title as quiz_title, c.title as course_title
                 FROM quiz_attempts qa
                 JOIN quizzes q ON qa.quiz_id=q.quiz_id
                 JOIN courses c ON q.course_id=c.course_id
                 WHERE qa.student_id=? AND (c.institution_id=? OR c.institution_id IS NULL)
                   AND q.institution_id IS NOT DISTINCT FROM c.institution_id
                 ORDER BY qa.attempted_at DESC LIMIT 20",
                'ii', $uid, TenantContext::require()
            ),
            'grades' => $db->fetchAll(
                "SELECT g.*, c.title as course_title, u.username as teacher_name
                 FROM grades g
                 JOIN courses c ON g.course_id=c.course_id
                 JOIN users u ON g.teacher_id=u.user_id
                 WHERE g.student_id=? AND (g.institution_id=? OR (g.institution_id IS NULL AND c.institution_id IS NULL))
                 ORDER BY g.graded_at DESC",
                'ii', $uid, TenantContext::require()
            ),
            'requests' => $db->fetchAll(
                "SELECT * FROM student_requests WHERE student_id=? AND institution_id=? ORDER BY created_at DESC LIMIT 20",
                'ii', $uid, TenantContext::require()
            ),
            'announcements' => $db->fetchAll(
                "SELECT * FROM announcements
                 WHERE institution_id IS NULL OR institution_id=?
                 ORDER BY is_pinned DESC, post_date DESC LIMIT 20",
                'i', TenantContext::require()
            ),
            default => [],
        };
    }

    public function getMyInstitutions(int $uid): array {
        return $this->db->fetchAll(
            "SELECT i.* FROM institutions i
             JOIN institution_users iu ON i.institution_id=iu.institution_id
             WHERE iu.user_id=? AND iu.institution_id=? AND iu.role_in_inst='student'",
            'ii', $uid, TenantContext::require()
        );
    }


    public function getCertificates(int $uid): array {
        return $this->db->fetchAll(
            "SELECT cert.*, c.title as course_title
             FROM certificates cert JOIN courses c ON cert.course_id=c.course_id
             WHERE cert.student_id=? AND (c.institution_id=? OR c.institution_id IS NULL)",
            'ii', $uid, TenantContext::require()
        );
    }


}
