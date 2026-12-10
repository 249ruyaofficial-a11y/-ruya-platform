<?php
use Ruya\Tenant\TenantContext;
// =====================================================
// app/Controllers/TeacherController.php
// =====================================================
require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../Models/CourseModel.php';
require_once __DIR__ . '/../Services/CourseService.php';

class TeacherController extends BaseController {

    private CourseModel                       $courses;
    private Database                          $db;
    private int                               $uid;
    private int                               $instId;
    private \Ruya\App\Services\CourseService  $courseService;

    public function __construct() {
        $this->db            = Database::getInstance();
        $this->courses       = new CourseModel();
        $this->uid           = (int)$_SESSION['user_id'];
        $this->instId        = TenantContext::require();
        $this->courseService = new \Ruya\App\Services\CourseService($this->courses, $this->db);
    }


    /**
     * index() — Router entry point (Strangler Fig ✓)
     */
    public function index(array $params = []): void
    {
        $uid        = (int)$_SESSION['user_id'];
        $active_tab = \Ruya\Core\Security::sanitizeString($_GET['tab'] ?? 'overview', 50);
        $result     = $this->handle();
        $msgType    = $result['type'];
        $msgText    = $result['text'];
        $myCourses  = $this->getMyCourses();
        $myStudents = $this->getMyStudents();
        $stats      = $this->getStats($myCourses, $myStudents);
        $tabData    = $this->getTabData($active_tab);
        $notifCount = \Ruya\Core\Notify::unreadCount($uid);
        require RUYA_ROOT . '/views/pages/teacher.php';
    }

        public function handle(): array {
        if (!$this->isPost()) return ['type' => '', 'text' => ''];
        $this->verifyCsrf();

        return match(true) {
            isset($_POST['add_course'])      => $this->addCourse(),
            isset($_POST['add_lesson'])      => $this->addLesson(),
            isset($_POST['toggle_publish'])  => $this->togglePublish(),
            isset($_POST['add_grade'])       => $this->addGrade(),
            isset($_POST['save_attendance']) => $this->saveAttendance(),
            isset($_POST['add_note'])        => $this->addNote(),
            default => ['type' => '', 'text' => ''],
        };
    }

    private function addCourse(): array {
        $this->authorize('courses.create');

        $result = $this->courseService->createCourse($this->uid, array_merge($_POST, [
            'institution_id' => TenantContext::require(),
        ]));

        return $result['success']
            ? $this->ok($result['message'])
            : $this->err($result['message']);
    }

    private function addLesson(): array {
        $result = $this->courseService->addLesson($this->uid, $_POST);

        return $result['success']
            ? $this->ok($result['message'])
            : $this->err($result['message']);
    }

    private function togglePublish(): array {
        $result = $this->courseService->togglePublish(
            $this->uid,
            $this->postInt('course_id'),
            (bool)$this->postInt('publish')
        );

        return $result['success']
            ? $this->ok($result['message'])
            : $this->err($result['message']);
    }

    private function addGrade(): array {
        $this->authorize('grades.edit');
        $sid = $this->postInt('student_id');
        $cid   = $this->postInt('grade_course');
        $type  = Security::sanitizeString($_POST['grade_type'] ?? '', 50);
        // v18: منع قيمة grade_type تخالف CHECK constraint الفعلي على الجدول
        $allowedGradeTypes = ['exam','midterm','final','quiz','assignment','participation'];
        if (!in_array($type, $allowedGradeTypes, true)) $type = 'exam';
        $score = $this->postFloat('score');
        $max   = $this->postFloat('max_score') ?: 100;
        $notes = $this->postStr('notes', 500);

        if (!$this->courses->isOwnedBy($cid, $this->uid)) {
            return $this->err('ليس لديك صلاحية على هذا الكورس');
        }

        // IDOR fix: تحقق أن الطالب مسجّل في هذا الكورس فعلاً
        $enrolled = $this->db->fetchOne(
            "SELECT e.enrollment_id FROM enrollments e
             JOIN institution_users iu ON iu.user_id=e.student_id
               AND iu.institution_id=e.institution_id AND iu.role_in_inst='student'
             WHERE e.student_id=? AND e.course_id=? AND e.institution_id=?
             LIMIT 1",
            'iii', $sid, $cid, $this->instId
        );
        if (!$enrolled) {
            return $this->err('الطالب غير مسجّل في هذا الكورس');
        }
        $this->db->transaction(function() use ($sid, $cid, $type, $score, $max, $notes) {
            $this->db->query(
                "DELETE FROM grades WHERE student_id=? AND course_id=? AND teacher_id=? AND grade_type=? AND institution_id=?",
                'iiisi', $sid, $cid, $this->uid, $type, $this->instId
            );
            // insert() يُضيف RETURNING grade_id تلقائياً
            $this->db->insert(
                "INSERT INTO grades (student_id, course_id, teacher_id, institution_id, grade_type, score, max_score, notes)
                 VALUES (?,?,?,?,?,?,?,?)",
                'iiiisdds', $sid, $cid, $this->uid, $this->instId, $type, $score, $max, $notes
            );
        });

        require_once __DIR__ . '/../../core/Notify.php';
        Notify::gradePosted($sid, '', $score . '/' . $max);

        return $this->ok('📊 تم تسجيل الدرجة');
    }

    private function saveAttendance(): array {
        $this->authorize('attendance.edit');
        $cid  = $this->postInt('att_course');
        $date = Security::sanitizeString($_POST['att_date'] ?? '', 10);

        if (!$this->courses->isOwnedBy($cid, $this->uid)) {
            return $this->err('غير مصرح بالوصول لهذه المادة');
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $this->err('تاريخ الحضور غير صالح');
        }

        if (!empty($_POST['attendance']) && is_array($_POST['attendance'])) {
            $this->db->transaction(function() use ($cid, $date) {
                foreach ($_POST['attendance'] as $sid => $status) {
                    $sid = (int)$sid;
                    $enrolled = $this->db->fetchOne(
                        "SELECT 1 FROM enrollments e
                         JOIN institution_users iu ON iu.user_id=e.student_id
                           AND iu.institution_id=e.institution_id AND iu.role_in_inst='student'
                         WHERE e.student_id=? AND e.course_id=? AND e.institution_id=? LIMIT 1",
                        'iii', $sid, $cid, $this->instId
                    );
                    if (!$enrolled) {
                        Logger::security('CROSS_TENANT_ATTENDANCE_BLOCKED', [
                            'teacher_id' => $this->uid, 'student_id' => $sid,
                            'course_id' => $cid, 'institution_id' => $this->instId,
                        ]);
                        continue;
                    }
                    $status = in_array($status, ['present','absent','late','excused'], true) ? $status : 'absent';
                    $this->db->query(
                        "INSERT INTO attendance (student_id,course_id,teacher_id,date,status)
                         VALUES (?,?,?,?,?)
                         ON CONFLICT (student_id, course_id, date) DO UPDATE SET status=EXCLUDED.status",
                        'iiiss', $sid, $cid, $this->uid, $date, $status
                    );
                }
            });
        }

        return $this->ok('✅ تم حفظ سجل الحضور');
    }

    private function addNote(): array {
        $sid  = $this->postInt('note_student');
        $note = $this->postStr('note_text', 1000);
        $priv = isset($_POST['is_private']) ? 1 : 0;

        // IDOR fix: تحقق أن الطالب مسجّل في كورس يملكه هذا المعلم
        $enrolled = $this->db->fetchOne(
            "SELECT e.enrollment_id, c.course_id FROM enrollments e
             JOIN courses c ON e.course_id=c.course_id
             JOIN institution_users iu ON iu.user_id=e.student_id
               AND iu.institution_id=e.institution_id AND iu.role_in_inst='student'
             WHERE e.student_id=? AND c.instructor_id=?
               AND c.institution_id=? AND e.institution_id=? LIMIT 1",
            'iiii', $sid, $this->uid, $this->instId, $this->instId
        );
        if (!$enrolled) {
            return $this->err('لا يمكن إضافة ملاحظة لطالب خارج كورساتك');
        }

        // insert() يُضيف RETURNING note_id تلقائياً
        $this->db->insert(
            "INSERT INTO teacher_notes (teacher_id, student_id, course_id, institution_id, note, is_private)
             VALUES (?,?,?,?,?,?)",
            'iiiisi', $this->uid, $sid, (int)$enrolled['course_id'], $this->instId, $note, $priv
        );

        return $this->ok('📌 تم إضافة الملاحظة');
    }

    // ---- Helpers ----
    // ok()/err() moved to BaseController

    // ---- Data للـ View ----

    public function getTabData(string $tab): array {
        return match($tab) {
            'courses'    => $this->getMyCourses(),
            'students'   => $this->getMyStudents(),
            'notes'      => $this->getNotes(),
            'attendance' => [],  // يُعبأ من getCourseStudents() عند اختيار كورس
            default      => [],
        };
    }

    public function getMyCourses(): array {
        return $this->db->fetchAll(
            "SELECT c.*,
             c.cached_enroll_count as enroll_count,
             c.cached_lesson_count as lesson_count
             FROM courses c WHERE c.instructor_id=? AND c.institution_id=? ORDER BY c.created_at DESC",
            'ii', $this->uid, $this->instId
        );
    }

    public function getMyStudents(): array {
        return $this->db->fetchAll(
            "SELECT u.user_id, u.username, u.email, u.avatar_url,
             COUNT(DISTINCT e.course_id) AS my_courses_count
             FROM enrollments e
             JOIN users u   ON e.student_id  = u.user_id
             JOIN courses c ON e.course_id   = c.course_id
             JOIN institution_users iu ON iu.user_id=e.student_id
               AND iu.institution_id=e.institution_id AND iu.role_in_inst='student'
             WHERE c.instructor_id = ? AND c.institution_id=? AND e.institution_id=? AND u.is_active = TRUE
             GROUP BY u.user_id, u.username, u.email, u.avatar_url
             ORDER BY u.username LIMIT 200",
            'iii', $this->uid, $this->instId, $this->instId
        );
    }

    public function getStats(array $courses, array $students): array {
        return [
            'courses'   => count($courses),
            'students'  => count($students),
            'published' => count(array_filter($courses, fn($c) => $c['is_published'])),
            'lessons'   => array_sum(array_column($courses, 'lesson_count')),
        ];
    }

    public function getCourseStudents(int $courseId, string $date): array {
        if (!$courseId || !$this->courses->isOwnedBy($courseId, $this->uid)) return [];
        return $this->db->fetchAll(
            "SELECT u.user_id, u.username,
             (SELECT status FROM attendance WHERE student_id=u.user_id AND course_id=? AND date=?) as att_status
             FROM enrollments e JOIN users u ON e.student_id=u.user_id
             JOIN institution_users iu ON iu.user_id=e.student_id
               AND iu.institution_id=e.institution_id AND iu.role_in_inst='student'
             WHERE e.course_id=? AND e.institution_id=? ORDER BY u.username",
            'isii', $courseId, $date, $courseId, $this->instId
        );
    }



    public function getNotes(): array {
        return $this->db->fetchAll(
            "SELECT tn.*, u.username as student_name
             FROM teacher_notes tn JOIN users u ON tn.student_id=u.user_id
             WHERE tn.teacher_id=? AND tn.institution_id=? ORDER BY tn.created_at DESC LIMIT 30",
            'ii', $this->uid, $this->instId
        );
    }


}
