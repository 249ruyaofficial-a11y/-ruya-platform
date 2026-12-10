<?php
use Ruya\Tenant\TenantContext;
// =====================================================
// app/Controllers/ParentController.php
// =====================================================
require_once __DIR__ . '/BaseController.php';

class ParentController extends BaseController {

    private int $uid;
    private int $instId;

    public function __construct() {
        $this->db  = Database::getInstance();
        $this->uid = (int)$_SESSION['user_id'];
        $this->instId = TenantContext::require();
    }

    // ---- Entry Point ----


    /**
     * index() — Router entry point (Strangler Fig ✓)
     */
    public function index(array $params = []): void
    {
        $uid            = (int)$_SESSION['user_id'];
        $active_tab     = \Ruya\Core\Security::sanitizeString($_GET['tab'] ?? 'overview', 50);
        $result         = $this->handle();
        $msgType        = $result['type'];
        $msgText        = $result['text'];
        $children       = $this->getChildren();

        // ── IDOR Prevention: تحقق أن child_id يخص هذا الوالد فعلاً ──
        $requested_child = (int)($_GET['child_id'] ?? 0);
        if ($requested_child && !$this->verifyChild($requested_child, $children)) {
            // محاولة IDOR — تجاهل الطلب وسجّل التحذير
            Logger::security('PARENT_IDOR_ATTEMPT', [
                'parent_id' => $uid,
                'requested_child' => $requested_child,
            ]);
            $requested_child = 0;
        }
        $selected_child = $requested_child ?: (int)($children[0]['user_id'] ?? 0);

        $notifCount     = \Ruya\Core\Notify::unreadCount($uid);
        $childData      = $selected_child ? $this->getChildData($selected_child) : [];
        $childCourses   = ($active_tab === 'courses'   && $selected_child) ? $this->getChildCourses($selected_child)   : [];
        $childGrades    = ($active_tab === 'grades'    && $selected_child) ? $this->getChildGrades($selected_child)    : [];
        $childRequests  = ($active_tab === 'requests'  && $selected_child) ? $this->getChildRequests($selected_child)  : [];
        $childReceipts  = ($active_tab === 'receipts'  && $selected_child) ? $this->getChildReceipts($selected_child)  : [];
        $childAttendance= ($active_tab === 'attendance'&& $selected_child) ? $this->getChildAttendance($selected_child): [];
        require RUYA_ROOT . '/views/pages/parent.php';
    }

        public function handle(): array {
        if (!$this->isPost()) return ['type' => '', 'text' => ''];
        $this->verifyCsrf();

        return match(true) {
            isset($_POST['submit_receipt']) => $this->submitReceipt(),
            isset($_POST['submit_request']) => $this->submitRequest(),
            default => ['type' => '', 'text' => ''],
        };
    }

    // ---- Data Methods ----

    public function getChildren(): array {
        return $this->db->cachedFetchAll(30,
            "SELECT u.user_id, u.username, u.email, u.avatar_url, u.is_active, ps.relation,
             COALESCE(ec.cnt, 0) AS enrolled_courses,
             COALESCE(lp.cnt, 0) AS lessons_done
             FROM parent_student ps
             JOIN institution_users piu ON piu.user_id=ps.parent_id
               AND piu.institution_id=? AND piu.role_in_inst='parent'
             JOIN institution_users siu ON siu.user_id=ps.student_id
               AND siu.institution_id=piu.institution_id AND siu.role_in_inst='student'
             JOIN users u ON ps.student_id=u.user_id AND u.deleted_at IS NULL
             LEFT JOIN (
                 SELECT student_id, COUNT(*) cnt FROM enrollments
                 WHERE institution_id=? GROUP BY student_id
             ) ec ON ec.student_id=u.user_id
             LEFT JOIN (
                 SELECT lp.student_id, COUNT(*) cnt
                 FROM lesson_progress lp
                 JOIN lessons l ON l.lesson_id=lp.lesson_id
                 JOIN courses c ON c.course_id=l.course_id
                 WHERE lp.completed=TRUE AND c.institution_id=?
                 GROUP BY lp.student_id
             ) lp ON lp.student_id=u.user_id
             WHERE ps.parent_id=?",
            'iiii', $this->instId, $this->instId, $this->instId, $this->uid
        );
    }

    private function assertChild(int $childId): void {
        $row = $this->db->fetchOne(
            "SELECT 1 FROM parent_student ps
             JOIN institution_users piu ON piu.user_id=ps.parent_id
               AND piu.institution_id=? AND piu.role_in_inst='parent'
             JOIN institution_users siu ON siu.user_id=ps.student_id
               AND siu.institution_id=piu.institution_id AND siu.role_in_inst='student'
             WHERE ps.parent_id=? AND ps.student_id=? LIMIT 1",
            'iii', $this->instId, $this->uid, $childId
        );
        if (!$row) throw new \RuntimeException('Child is not linked to this parent in the current institution');
    }

    public function getChildData(int $childId): array {
        $this->assertChild($childId);
        // SECURITY FIX (SEC-005): SELECT * كان يُعيد password hash وبيانات حساسة
        // نُحدد الحقول المطلوبة فقط
        return $this->db->fetchOne(
            "SELECT user_id, username, email, avatar_url, phone, bio,
                    is_active, last_login, created_at
             FROM users WHERE user_id=?",
            'i', $childId
        ) ?? [];
    }

    public function getChildCourses(int $childId): array {
        $this->assertChild($childId);
        return $this->db->cachedFetchAll(60,
            "SELECT c.course_id, c.title, c.thumbnail_url, c.level, c.price,
             c.cached_lesson_count AS total_lessons,
             u.username AS instructor_name,
             COALESCE(prog.done_lessons, 0) AS done_lessons,
             e.enrolled_at
             FROM enrollments e
             JOIN courses c ON e.course_id = c.course_id
             JOIN users u   ON c.instructor_id = u.user_id
             LEFT JOIN (
                 SELECT l.course_id, COUNT(*) AS done_lessons
                 FROM lesson_progress lp
                 JOIN lessons l ON lp.lesson_id = l.lesson_id
                 JOIN courses pc ON pc.course_id=l.course_id
                 WHERE lp.student_id = ? AND lp.completed = TRUE AND (pc.institution_id=? OR pc.institution_id IS NULL)
                 GROUP BY l.course_id
             ) prog ON prog.course_id = c.course_id
             WHERE e.student_id = ? AND (e.institution_id=? OR (e.institution_id IS NULL AND c.institution_id IS NULL))
             ORDER BY e.enrolled_at DESC LIMIT 50",
            'iiii', $childId, $this->instId, $childId, $this->instId
        );
    }

    public function getChildGrades(int $childId): array {
        $this->assertChild($childId);
        return $this->db->fetchAll(
            "SELECT g.*, c.title as course_title, u.username as teacher_name
             FROM grades g
             JOIN courses c ON g.course_id = c.course_id
             JOIN users u ON g.teacher_id = u.user_id
             WHERE g.student_id = ? AND g.institution_id=? ORDER BY g.graded_at DESC LIMIT 20",
            'ii', $childId, $this->instId
        );
    }

    public function getChildRequests(int $childId): array {
        $this->assertChild($childId);
        return $this->db->fetchAll(
            "SELECT * FROM student_requests WHERE student_id=? AND institution_id=? ORDER BY created_at DESC LIMIT 10",
            'ii', $childId, $this->instId
        );
    }

    public function getChildReceipts(int $childId): array {
        $this->assertChild($childId);
        return $this->db->fetchAll(
            "SELECT * FROM payment_receipts WHERE student_id=? AND institution_id=? ORDER BY uploaded_at DESC LIMIT 10",
            'ii', $childId, $this->instId
        );
    }

    public function getChildAttendance(int $childId): array {
        $this->assertChild($childId);
        $row = $this->db->fetchOne(
            "SELECT
             SUM(CASE WHEN a.status='present' THEN 1 ELSE 0 END) as present_count,
             SUM(CASE WHEN a.status='absent'  THEN 1 ELSE 0 END) as absent_count,
             COUNT(*) as total
             FROM attendance a
             JOIN courses c ON c.course_id=a.course_id
             WHERE a.student_id=? AND c.institution_id=?
               AND a.date >= CURRENT_DATE - INTERVAL '30 days'",
            'ii', $childId, $this->instId
        );
        $total   = (int)($row['total'] ?? 0);
        $present = (int)($row['present_count'] ?? 0);
        return [
            'present_count' => $present,
            'absent_count'  => (int)($row['absent_count'] ?? 0),
            'total'         => $total,
            'percent'       => $total > 0 ? round($present / $total * 100) : 0,
        ];
    }

    /** Verify that $childId is actually a child of the current parent */
    public function verifyChild(int $childId, array $children): bool {
        foreach ($children as $ch) {
            if ((int)$ch['user_id'] === $childId) return true;
        }
        return false;
    }

    /**
     * v18: يشتقّ institution_id الفعلية للطالب من institution_users بدل
     * الثقة بأي قيمة يُرسلها العميل. يُستدعى فقط بعد verifyChild().
     */
    private function resolveStudentInstitutionId(int $studentId): ?int {
        $row = $this->db->fetchOne(
            "SELECT institution_id FROM institution_users WHERE user_id=? AND institution_id=? AND role_in_inst='student' LIMIT 1",
            'ii', $studentId, $this->instId
        );
        return isset($row['institution_id']) ? (int)$row['institution_id'] : null;
    }

    // ---- Actions ----

    private function submitReceipt(): array {
        $selectedChild = (int)($_POST['selected_child'] ?? 0);
        if (!$selectedChild) return $this->err('يرجى تحديد الطفل');

        // Re-verify ownership server-side
        $children = $this->getChildren();
        if (!$this->verifyChild($selectedChild, $children)) {
            return $this->err('غير مصرح');
        }

        $v = Validator::make($_POST, [
            'amount'      => 'required|numeric',
            'description' => 'required|max:500',
        ]);
        if ($v->fails()) return $this->err($v->firstError());

        $amount  = (float)$_POST['amount'];
        $desc    = Security::sanitizeString($_POST['description'], 500);
        $instId  = $this->resolveStudentInstitutionId($selectedChild); // v18 fix

        if ($amount <= 0) return $this->err('المبلغ يجب أن يكون أكبر من صفر');

        $this->db->query(
            "INSERT INTO payment_receipts (student_id, institution_id, uploaded_by, amount, description, status)
             VALUES (?,?,?,?,?,'pending')",
            'iiids', $selectedChild, $instId, $this->uid, $amount, $desc
        );

        Notify::send($this->uid, '✅ تم رفع الإيصال', 'سيتم مراجعته من قبل الإدارة', 'success');
        Auth::logActivity('submit_receipt', 'payment_receipts', null);

        return $this->ok('✅ تم رفع الإيصال بنجاح');
    }

    private function submitRequest(): array {
        $selectedChild = (int)($_POST['selected_child'] ?? 0);
        if (!$selectedChild) return $this->err('يرجى تحديد الطفل');

        $children = $this->getChildren();
        if (!$this->verifyChild($selectedChild, $children)) {
            return $this->err('غير مصرح');
        }

        $allowedTypes = ['medical_excuse', 'certificate', 'transcript', 'other'];
        $type  = in_array($_POST['req_type'] ?? '', $allowedTypes) ? $_POST['req_type'] : 'other';
        $title = Security::sanitizeString($_POST['req_title'] ?? '', 200);
        $desc  = Security::sanitizeString($_POST['req_desc'] ?? '', 1000);
        $instId = $this->resolveStudentInstitutionId($selectedChild); // v18 fix

        if (!$title) return $this->err('عنوان الطلب مطلوب');

        $this->db->query(
            "INSERT INTO student_requests (student_id, submitted_by, institution_id, type, title, description, status)
             VALUES (?,?,?,?,?,?,'pending')",
            'iiisss', $selectedChild, $this->uid, $instId, $type, $title, $desc
        );

        Auth::logActivity('submit_request', 'student_requests', null);
        return $this->ok('📋 تم تقديم الطلب بنجاح');
    }
}
