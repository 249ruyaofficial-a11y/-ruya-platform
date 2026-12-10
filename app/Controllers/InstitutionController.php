<?php
use Ruya\Tenant\TenantContext;
// =====================================================
// app/Controllers/InstitutionController.php
// =====================================================
require_once __DIR__ . '/BaseController.php';

class InstitutionController extends BaseController {

    private int   $uid;
    private ?int  $instId  = null;
    private array $institution = [];

    public function __construct() {
        $this->db  = Database::getInstance();
        $this->uid = (int)$_SESSION['user_id'];
        $this->instId = TenantContext::require();
        $this->loadInstitution();
    }

    private function loadInstitution(): void {
        $inst = $this->db->fetchOne(
            "SELECT i.* FROM institutions i
             JOIN institution_users iu ON i.institution_id=iu.institution_id
             WHERE iu.user_id=? AND iu.institution_id=? AND iu.role_in_inst='admin' LIMIT 1",
            'ii', $this->uid, $this->instId
        );
        if (!$inst) {
            $inst = $this->db->fetchOne(
                "SELECT * FROM institutions WHERE owner_user_id=? AND institution_id=? LIMIT 1",
                'ii', $this->uid, $this->instId
            );
        }
        if (!$inst) throw new \RuntimeException('Authenticated user is not an administrator of the current institution');
        $this->institution = $inst;
    }

    // ---- Entry Point ----


    /**
     * index() — Router entry point (Strangler Fig ✓)
     */
    public function index(array $params = []): void
    {
        $uid         = (int)$_SESSION['user_id'];
        $active_tab  = \Ruya\Core\Security::sanitizeString($_GET['tab'] ?? 'overview', 50);
        $result      = $this->handle();
        $msgType     = $result['type'];
        $msgText     = $result['text'];
        $institution = $this->getInstitution();
        $instId      = $this->getInstId();
        $stats       = $this->getStats();
        $tabData     = $this->getTabData($active_tab);
        $notifCount  = \Ruya\Core\Notify::unreadCount($uid);
        require RUYA_ROOT . '/views/pages/institution.php';
    }

        public function handle(): array {
        if (!$this->isPost() || !$this->instId) return ['type' => '', 'text' => ''];
        $this->verifyCsrf();

        return match(true) {
            isset($_POST['verify_receipt'])   => $this->verifyReceipt(true),
            isset($_POST['reject_receipt'])   => $this->verifyReceipt(false),
            isset($_POST['process_request'])  => $this->processRequest(),
            isset($_POST['add_announcement']) => $this->addAnnouncement(),
            isset($_POST['save_branding'])    => $this->saveBranding(),
            default => ['type' => '', 'text' => ''],
        };
    }

    // ---- Getters ----

    public function getInstitution(): array { return $this->institution; }
    public function getInstId(): ?int       { return $this->instId; }

    public function getStats(): array {
        if (!$this->instId) return [];
        $row = $this->db->cachedFetchOne(60, 
            "SELECT
             COUNT(*) FILTER (WHERE iu.role_in_inst='student') AS students,
             COUNT(*) FILTER (WHERE iu.role_in_inst='teacher') AS teachers,
             COUNT(*) FILTER (WHERE iu.role_in_inst='parent')  AS parents,
             COALESCE(cr.course_count,  0) AS courses,
             COALESCE(pr.pending_count, 0) AS pending_receipts,
             COALESCE(sr.request_count, 0) AS pending_requests
             FROM institution_users iu
             LEFT JOIN (SELECT COUNT(*) course_count  FROM courses          WHERE institution_id=? AND is_published=TRUE) cr ON TRUE
             LEFT JOIN (SELECT COUNT(*) pending_count FROM payment_receipts WHERE institution_id=? AND status='pending')  pr ON TRUE
             LEFT JOIN (SELECT COUNT(*) request_count FROM student_requests WHERE institution_id=? AND status='pending')  sr ON TRUE
             WHERE iu.institution_id=?",
            'iiii', $this->instId, $this->instId, $this->instId, $this->instId
        );
        return $row ?? [];
    }

    public function getTabData(string $tab): array {
        if (!$this->instId) return [];

        return match($tab) {
            'students' => $this->getStudents(),
            'teachers' => $this->getTeachers(),
            'courses'  => $this->getCourses(),
            'receipts' => $this->getReceipts(),
            'requests' => $this->getPendingRequests(),
            'announcements' => $this->getAnnouncements(),
            default    => [],
        };
    }

    public function getOverviewData(): array {
        return [
            'students'      => $this->getStudents(5),
            'announcements' => $this->getAnnouncements(3),
        ];
    }

    private function getStudents(int $limit = 100): array {
        $lim = $limit > 0 ? "LIMIT {$limit}" : '';
        return $this->db->cachedFetchAll(30, 
            "SELECT u.*, iu.grade_level, iu.section, iu.student_number, iu.joined_at
             FROM users u JOIN institution_users iu ON u.user_id=iu.user_id
             WHERE iu.institution_id=? AND iu.role_in_inst='student'
               AND u.is_active=TRUE AND u.deleted_at IS NULL
             ORDER BY u.username {$lim}",
            'i', $this->instId
        );
    }

    private function getTeachers(): array {
        return $this->db->fetchAll(
            "SELECT u.*, iu.joined_at,
             (SELECT COUNT(*) FROM courses WHERE instructor_id=u.user_id AND institution_id=?) as course_count
             FROM users u JOIN institution_users iu ON u.user_id=iu.user_id
             WHERE iu.institution_id=? AND iu.role_in_inst='teacher'
               AND u.is_active=TRUE AND u.deleted_at IS NULL
             ORDER BY u.username",
            'ii', $this->instId, $this->instId
        );
    }

    private function getCourses(): array {
        return $this->db->fetchAll(
            "SELECT c.*, u.username as instructor_name,
             c.cached_enroll_count as enroll_count,
             c.cached_lesson_count as lesson_count
             FROM courses c JOIN users u ON c.instructor_id=u.user_id
             JOIN institution_users iu ON iu.user_id=c.instructor_id
               AND iu.institution_id=c.institution_id AND iu.role_in_inst='teacher'
             WHERE c.institution_id=? ORDER BY c.created_at DESC",
            'i', $this->instId
        );
    }

    private function getReceipts(): array {
        return $this->db->fetchAll(
            "SELECT pr.*, u.username as student_name, u.email as student_email
             FROM payment_receipts pr JOIN users u ON pr.student_id=u.user_id
             JOIN institution_users iu ON iu.user_id=pr.student_id
               AND iu.institution_id=pr.institution_id AND iu.role_in_inst='student'
             WHERE pr.institution_id=? ORDER BY pr.uploaded_at DESC LIMIT 50",
            'i', $this->instId
        );
    }

    private function getPendingRequests(): array {
        return $this->db->fetchAll(
            "SELECT sr.*, u.username as student_name
             FROM student_requests sr JOIN users u ON sr.student_id=u.user_id
             JOIN institution_users iu ON iu.user_id=sr.student_id
               AND iu.institution_id=sr.institution_id AND iu.role_in_inst='student'
             WHERE sr.institution_id=? ORDER BY sr.created_at DESC LIMIT 50",
            'i', $this->instId
        );
    }

    private function getAnnouncements(int $limit = 30): array {
        return $this->db->fetchAll(
            "SELECT * FROM announcements
             WHERE institution_id=? OR institution_id IS NULL
             ORDER BY is_pinned DESC, post_date DESC LIMIT {$limit}",
            'i', $this->instId
        );
    }

    // ---- Actions ----

    private function verifyReceipt(bool $approve): array {
        $rid = $this->postInt('receipt_id');
        if (!$rid) return $this->err('معرف الإيصال مطلوب');

        // Resolve the receipt inside this institution before changing state or notifying anyone.
        $receipt = $this->db->fetchOne(
            'SELECT * FROM payment_receipts WHERE receipt_id=? AND institution_id=? LIMIT 1',
            'ii', $rid, $this->instId
        );
        if (!$receipt) return $this->err('الإيصال غير موجود');
        $status = $approve ? 'verified' : 'rejected';
        if ($approve) {
            $this->db->query(
                "UPDATE payment_receipts SET status='verified', verified_by=?, verified_at=NOW()
                 WHERE receipt_id=? AND institution_id=?",
                'iii', $this->uid, $rid, $this->instId
            );
        } else {
            $this->db->query(
                "UPDATE payment_receipts SET status='rejected'
                 WHERE receipt_id=? AND institution_id=?",
                'ii', $rid, $this->instId
            );
        }

        Notify::paymentVerified($receipt['uploaded_by'], $status);
        Auth::logActivity('receipt_' . $status, 'payment_receipts', $rid);

        return $approve
            ? $this->ok('✅ تم قبول إيصال الدفع')
            : ['type' => 'warning', 'text' => '❌ تم رفض الإيصال'];
    }

    private function processRequest(): array {
        $reqId  = $this->postInt('request_id');
        $allowed = ['approved', 'rejected', 'processing'];
        $status = in_array($_POST['req_status'] ?? '', $allowed) ? $_POST['req_status'] : 'processing';
        $notes  = Security::sanitizeString($_POST['response_notes'] ?? '', 500);

        $req = $this->db->fetchOne(
            'SELECT * FROM student_requests WHERE request_id=? AND institution_id=? LIMIT 1',
            'ii', $reqId, $this->instId
        );
        if (!$req) return $this->err('الطلب غير موجود');

        $this->db->query(
            "UPDATE student_requests SET status=?, response_notes=?, processed_by=?, processed_at=NOW()
             WHERE request_id=? AND institution_id=?",
            'ssiii', $status, $notes, $this->uid, $reqId, $this->instId
        );
        Notify::requestStatusChanged($req['student_id'], $req['title'], $status);
        Auth::logActivity('process_request', 'student_requests', $reqId);

        return $this->ok('✅ تم تحديث حالة الطلب');
    }

    private function addAnnouncement(): array {
        $v = Validator::make($_POST, [
            'ann_title'   => 'required|max:200',
            'ann_content' => 'required|max:2000',
        ]);
        if ($v->fails()) return $this->err($v->firstError());

        $title   = Security::sanitizeString($_POST['ann_title'],   200);
        $content = Security::sanitizeString($_POST['ann_content'], 2000);
        $pinned  = isset($_POST['is_pinned']) ? 1 : 0;

        $this->db->query(
            "INSERT INTO announcements (institution_id, author_id, title, content, is_pinned)
             VALUES (?,?,?,?,?)",
            'iissi', $this->instId, $this->uid, $title, $content, $pinned
        );

        Auth::logActivity('add_announcement', 'announcements', null);
        return $this->ok('📢 تم نشر الإعلان');
    }

    private function saveBranding(): array {
        if (!Tenant::hasFeature('white_label')) {
            return $this->err('هذه الخاصية غير متاحة في اشتراكك الحالي');
        }

        $allowed = ['primary_color', 'accent_color', 'font_family', 'footer_text', 'support_email', 'custom_css'];
        $data = array_intersect_key($_POST, array_flip($allowed));

        // Sanitize branding values
        foreach ($data as $k => &$v) {
            $v = Security::sanitizeString((string)$v, $k === 'custom_css' ? 5000 : 200);
        }

        (new SubscriptionModel())->saveBranding($this->instId, $data);
        Auth::logActivity('save_branding', 'institutions', $this->instId);

        return $this->ok('🎨 تم حفظ الهوية البصرية');
    }
}
