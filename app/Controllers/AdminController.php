<?php
// =====================================================
// app/Controllers/AdminController.php
// =====================================================
require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../Models/UserModel.php';
require_once __DIR__ . '/../Models/CourseModel.php';

class AdminController extends BaseController {

    private UserModel   $users;
    private CourseModel $courses;
    private Database    $db;
    private int         $uid;
    private bool        $isOwner;

    public function __construct() {
        $this->db      = Database::getInstance();
        $this->users   = new UserModel();
        $this->courses = new CourseModel();
        $this->uid     = (int)$_SESSION['user_id'];
        $this->isOwner = $_SESSION['role_id'] == ROLE_OWNER;
    }

    /**
     * index() — Router entry point
     * يُشغَّل من routes.php عبر: [AdminController::class, 'index']
     * يحلّ محل: require admin_page.php
     */
    public function index(array $params = []): void {
        // Business logic
        $result     = $this->handle();
        $stats      = $this->getStats();
        $uid        = $this->uid;
        $isOwner    = $this->isOwner;
        $active_tab = \Ruya\Core\Security::sanitizeString($_GET['tab'] ?? 'overview', 50);
        $tabData    = $this->getTabData($active_tab);
        $notifCount = \Ruya\Core\Notify::unreadCount($uid);

        $msgType = $result['type'];
        $msgText = $result['text'];

        $institutions = $active_tab === 'institutions' ? $tabData : [];
        $courses      = $active_tab === 'courses'       ? $tabData : [];
        $enrs         = $active_tab === 'enrollments'   ? $tabData : [];
        $anns         = $active_tab === 'announcements' ? $tabData : [];
        $receipts     = $active_tab === 'receipts'      ? $tabData : [];
        $requests     = $active_tab === 'requests'      ? $tabData : [];
        $logs         = $active_tab === 'logs'          ? $tabData : [];

        // Render view (admin_page.php الآن view-only)
        require RUYA_ROOT . '/views/pages/admin.php';
    }

    /**
     * handle() — يُوزّع الـ POST actions
     */
    public function handle(): array {
        if (!$this->isPost()) return ['type' => '', 'text' => ''];
        $this->verifyCsrf();

        return match(true) {
            isset($_POST['add_institution'])    => $this->addInstitution(),
            isset($_POST['change_role'])        => $this->changeRole(),
            isset($_POST['toggle_user'])        => $this->toggleUser(),
            isset($_POST['delete_user'])        => $this->deleteUser(),
            isset($_POST['toggle_course'])      => $this->toggleCourse(),
            isset($_POST['add_announcement'])   => $this->addAnnouncement(),
            isset($_POST['delete_announcement'])=> $this->deleteAnnouncement(),
            isset($_POST['approve_receipt'])    => $this->approveReceipt(),
            isset($_POST['reject_receipt'])     => $this->rejectReceipt(),
            isset($_POST['reply_request'])      => $this->replyRequest(),
            default => ['type' => '', 'text' => ''],
        };
    }

    // ---- Actions ----

    private function addInstitution(): array {
        Gate::authorize('institutions.create');

        $v = Validator::make($_POST)
            ->required('inst_name', 'اسم المؤسسة')
            ->max('inst_name', 150, 'اسم المؤسسة')
            ->email('inst_email')
            ->phone('inst_phone');

        if ($v->fails()) return $this->err($v->firstError());

        $name  = $v->get('inst_name');
        $type  = $v->get('inst_type');
        $plan  = $v->get('inst_plan');
        $email = $v->get('inst_email');
        $phone = $v->get('inst_phone');

        $instEmail = $email ?: strtolower(str_replace(' ', '', $name)) . '@ruya.edu';

        // SECURITY FIX (SEC-002): كلمة مرور عشوائية بدلاً من Changeme1
        // 16 بايت → 32 حرف hex → آمن cryptographically
        $tempPass = bin2hex(random_bytes(16));
        $hash     = Auth::hashPassword($tempPass);

        // RETURNING user_id — ضروري في PostgreSQL لضمان الحصول على الـ ID الصحيح
        $stmtUser = $this->db->query(
            "INSERT INTO users (username, email, password, role_id) VALUES (?,?,?,?) RETURNING user_id",
            'sssi', 'إدارة ' . $name, $instEmail, $hash, ROLE_INSTITUTION
        );
        $rowUser   = $stmtUser instanceof \PDOStatement ? $stmtUser->fetch() : null;
        $newUserId = $rowUser ? (int)$rowUser['user_id'] : 0;

        if (!$newUserId) return $this->err('فشل إنشاء حساب المؤسسة');

        // RETURNING institution_id
        $stmtInst = $this->db->query(
            "INSERT INTO institutions (name, type, subscription_plan, email, phone, owner_user_id)
             VALUES (?,?,?,?,?,?) RETURNING institution_id",
            'sssssi', $name, $type, $plan, $email, $phone, $newUserId
        );
        $rowInst = $stmtInst instanceof \PDOStatement ? $stmtInst->fetch() : null;
        $instId  = $rowInst ? (int)$rowInst['institution_id'] : 0;

        if (!$instId) return $this->err('فشل إنشاء سجل المؤسسة');

        // institution_users لا يحتاج RETURNING (لا نستخدم ID الناتج)
        $this->db->query(
            "INSERT INTO institution_users (institution_id, user_id, role_in_inst) VALUES (?,?,'admin')",
            'ii', $instId, $newUserId
        );

        // FIX H5: إجبار تغيير كلمة المرور المؤقتة عند أول دخول
        $this->db->query(
            "UPDATE users SET must_change_password = TRUE WHERE user_id = ?",
            'i', $newUserId
        );

        Auth::logActivity('add_institution', 'institution', $instId);
        \Ruya\App\Services\AuditService::log('institution.create', 'institutions', $instId);

        // إرسال كلمة المرور المؤقتة بالبريد الإلكتروني عبر Queue
        try {
            \Ruya\Core\Notify::sendEmail(
                $instEmail,
                'بيانات دخول مؤسستك — منصة رؤية',
                'welcome',
                [
                    'name'      => 'إدارة ' . $name,
                    'temp_pass' => $tempPass,
                    'login_url' => (defined('APP_URL') ? APP_URL : '') . '/login',
                    'note'      => 'يُرجى تغيير كلمة المرور فور تسجيل الدخول لأول مرة.',
                ],
                'high'
            );
        } catch (\Throwable $e) {
            Logger::warning('Failed to queue institution welcome email', [
                'institution_id' => $instId,
                'email'          => $instEmail,
                'error'          => $e->getMessage(),
            ]);
        }

        return $this->ok("✅ تم إضافة المؤسسة وإرسال بيانات الدخول إلى البريد الإلكتروني: {$instEmail}");
    }

    private function changeRole(): array {
        $targetId = $this->postInt('user_id');
        $newRole  = $this->postInt('role_id');

        if ($targetId === $this->uid)  return $this->err('لا يمكنك تغيير دورك الخاص');
        if ($newRole === ROLE_OWNER)   return $this->err('لا يمكن تعيين دور المالك');
        if (!$this->isOwner && $newRole <= ROLE_ADMIN) return $this->err('غير مصرح');

        $this->users->changeRole($targetId, $newRole);
        Auth::logActivity('change_role', 'user', $targetId);
        Logger::security('ADMIN_CHANGE_ROLE', ['target' => $targetId, 'new_role' => $newRole, 'by' => $this->uid]);
        return $this->ok('✅ تم تحديث الصلاحية');
    }

    private function toggleUser(): array {
        $targetId = $this->postInt('user_id');
        $active   = $this->postInt('is_active');

        if ($targetId === $this->uid) return $this->err('لا يمكنك تعطيل حسابك الخاص');

        $this->users->setActive($targetId, (bool)$active);
        Auth::logActivity($active ? 'activate_user' : 'deactivate_user', 'user', $targetId);
        return $this->ok($active ? '✅ تم تفعيل المستخدم' : '⚠️ تم تعطيل المستخدم');
    }

    private function deleteUser(): array {
        Gate::authorize('users.delete');
        $targetId = $this->postInt('user_id');

        // v18 CRITICAL FIX: كان DELETE FROM users حقيقياً — ON DELETE CASCADE
        // على grades/attendance/quiz_attempts/institution_users وغيرها كان
        // يدمّر نهائياً السجلات الأكاديمية لأي مستخدم محذوف. UserModel::
        // softDelete() موجودة مسبقاً (نمط deleted_at المستخدم في ExamModel/
        // CourseModel) لكن لم تكن تُستدعى من أي مكان.
        if ($targetId === $this->uid) return $this->err('لا يمكنك حذف حسابك الخاص');

        $target = $this->users->find($targetId);
        if (!$target || in_array((int)$target['role_id'], [ROLE_OWNER, ROLE_ADMIN], true)) {
            return $this->err('غير مصرح بحذف هذا الحساب');
        }

        $this->users->softDelete($targetId);
        Auth::logActivity('delete_user', 'user', $targetId);
        \Ruya\App\Services\AuditService::deleted('users', $targetId, []);
        Logger::security('ADMIN_DELETE_USER', ['target' => $targetId, 'by' => $this->uid]);
        return $this->ok('🗑️ تم حذف المستخدم');
    }

    private function toggleCourse(): array {
        Gate::authorize('courses.publish');
        $cid     = $this->postInt('course_id');
        $publish = $this->postInt('publish');

        // v18: عزل المؤسسات — مركزي عبر TenantContext
        $tenantId = \Ruya\Tenant\TenantContext::id();
        if ($tenantId !== null) {
            $course = $this->db->fetchOne(
                "SELECT institution_id FROM courses WHERE course_id=?", 'i', $cid
            );
            if (!$course || (int)$course['institution_id'] !== $tenantId) {
                return $this->err('لا تملك صلاحية على هذا الكورس');
            }
        }

        $this->courses->setPublished($cid, (bool)$publish);
        Auth::logActivity($publish ? 'publish_course' : 'unpublish_course', 'course', $cid);
        return $this->ok($publish ? '✅ تم نشر الكورس' : '⚙️ تم إخفاء الكورس');
    }

    private function addAnnouncement(): array {
        Gate::authorize('announcements.create');
        $title   = $this->postStr('ann_title', 200);
        $content = $this->postStr('ann_content', 2000);
        $pinned  = isset($_POST['is_pinned']) ? 1 : 0;

        if (!$title) return $this->err('عنوان الإعلان مطلوب');

        $tenantId = \Ruya\Tenant\TenantContext::id();
        $this->db->query(
            "INSERT INTO announcements (institution_id, author_id, title, content, is_pinned) VALUES (?,?,?,?,?)",
            'iissi', $tenantId, $this->uid, $title, $content, $pinned
        );

        require_once __DIR__ . '/../../core/Notify.php';
        // v18: كان يبث بلا institutionId — ROLE_INSTITUTION يملك
        // announcements.create فكان بث إعلان مؤسسة واحدة يصل لكل المنصة.
        Notify::broadcast($title, $content, 'system', \Ruya\Tenant\TenantContext::id());

        Auth::logActivity('add_announcement', 'announcement');
        return $this->ok('📢 تم نشر الإعلان وإرساله للجميع');
    }

    private function deleteAnnouncement(): array {
        Gate::authorize('announcements.delete');
        $aid = $this->postInt('ann_id');
        // v18: عزل المؤسسات — مركزي عبر TenantContext
        $tenantId = \Ruya\Tenant\TenantContext::id();
        if ($tenantId !== null) {
            $ann = $this->db->fetchOne(
                "SELECT institution_id FROM announcements WHERE announcement_id=? AND institution_id=?",
                'ii', $aid, $tenantId
            );
            if (!$ann) return $this->err('لا تملك صلاحية حذف هذا الإعلان');
            $this->db->query(
                "DELETE FROM announcements WHERE announcement_id=? AND institution_id=?",
                'ii', $aid, $tenantId
            );
        } else {
            $this->db->query("DELETE FROM announcements WHERE announcement_id=?", 'i', $aid);
        }
        Auth::logActivity('delete_announcement', 'announcement', $aid);
        return $this->ok('🗑️ تم حذف الإعلان');
    }

    private function approveReceipt(): array {
        Gate::authorize('receipts.approve');
        $rid = $this->postInt('receipt_id');
        // v18: عزل المؤسسات — مركزي عبر TenantContext
        $tenantId = \Ruya\Tenant\TenantContext::id();
        if ($tenantId !== null) {
            $receipt = $this->db->fetchOne(
                "SELECT institution_id FROM payment_receipts WHERE receipt_id=? AND institution_id=?",
                'ii', $rid, $tenantId
            );
            if (!$receipt || (int)$receipt['institution_id'] !== $tenantId) {
                return $this->err('لا تملك صلاحية على هذا الإيصال');
            }
        }
        // v18 CRITICAL FIX: reviewed_by/reviewed_at غير موجودة في الجدول
        // إطلاقاً، وstatus='approved' يخالف CHECK constraint (فقط
        // pending/verified/rejected). كل استدعاء كان سيفشل بخطأ DB.
        // الأعمدة الصحيحة (verified_by/verified_at/'verified') مطابقة
        // لما تستخدمه InstitutionController::verifyReceipt() فعلياً.
        $this->db->query(
            "UPDATE payment_receipts SET status='verified', verified_by=?, verified_at=NOW() WHERE receipt_id=? AND (institution_id=? OR ? IS NULL)",
            'iiii', $this->uid, $rid, $tenantId, $tenantId
        );
        return $this->ok('✅ تم قبول الإيصال');
    }

    private function rejectReceipt(): array {
        Gate::authorize('receipts.reject');
        $rid    = $this->postInt('receipt_id');
        $reason = $this->postStr('reject_reason', 300);
        // v18: عزل المؤسسات — مركزي عبر TenantContext
        $tenantId = \Ruya\Tenant\TenantContext::id();
        if ($tenantId !== null) {
            $receipt = $this->db->fetchOne(
                "SELECT institution_id FROM payment_receipts WHERE receipt_id=? AND institution_id=?",
                'ii', $rid, $tenantId
            );
            if (!$receipt || (int)$receipt['institution_id'] !== $tenantId) {
                return $this->err('لا تملك صلاحية على هذا الإيصال');
            }
        }
        // v18 CRITICAL FIX: reviewed_by/reviewed_at/notes غير موجودة إطلاقاً.
        // status='rejected' صالحة (ضمن CHECK)؛ سبب الرفض يُحفَظ في
        // activity_log.extra_data بدل عمود غير موجود.
        $this->db->query(
            "UPDATE payment_receipts SET status='rejected' WHERE receipt_id=? AND (institution_id=? OR ? IS NULL)",
            'iii', $rid, $tenantId, $tenantId
        );
        Auth::logActivity('reject_receipt', 'payment_receipts', $rid, ['reason' => $reason]);
        return $this->ok('❌ تم رفض الإيصال');
    }

    private function replyRequest(): array {
        Gate::authorize('requests.reply');
        $reqId = $this->postInt('request_id');
        $reply = $this->postStr('reply_text', 1000);
        $status = in_array($_POST['req_status'] ?? '', ['pending','approved','rejected','completed'])
            ? $_POST['req_status']
            : 'pending';
        // v18: عزل المؤسسات — مركزي عبر TenantContext
        $tenantId = \Ruya\Tenant\TenantContext::id();
        if ($tenantId !== null) {
            $req = $this->db->fetchOne(
                "SELECT institution_id FROM student_requests WHERE request_id=? AND institution_id=?",
                'ii', $reqId, $tenantId
            );
            if (!$req || (int)$req['institution_id'] !== $tenantId) {
                return $this->err('لا تملك صلاحية على هذا الطلب');
            }
        }
        $this->db->query(
            "UPDATE student_requests SET status=?, admin_reply=?, replied_by=?, replied_at=NOW()
             WHERE request_id=? AND (institution_id=? OR ? IS NULL)",
            'ssiiii', $status, $reply, $this->uid, $reqId, $tenantId, $tenantId
        );
        return $this->ok('💬 تم الرد على الطلب');
    }

    // ---- Helpers ----

    // ok()/err() moved to BaseController

    // ---- Data للـ View ----

    public function getStats(): array {
        // Platform admins may use the global aggregate. Institution admins
        // receive a tenant-scoped aggregate only.
        if (!Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
            $instId = \Ruya\Tenant\TenantContext::require();
            return [
                'total_users' => $this->db->count('SELECT COUNT(*) FROM institution_users WHERE institution_id=?', 'i', $instId),
                'students' => $this->db->count("SELECT COUNT(*) FROM institution_users WHERE institution_id=? AND role_in_inst='student'", 'i', $instId),
                'teachers' => $this->db->count("SELECT COUNT(*) FROM institution_users WHERE institution_id=? AND role_in_inst='teacher'", 'i', $instId),
                'institutions' => 1,
                'courses' => $this->db->count('SELECT COUNT(*) FROM courses WHERE institution_id=? AND deleted_at IS NULL', 'i', $instId),
                'published_courses' => $this->db->count('SELECT COUNT(*) FROM courses WHERE institution_id=? AND is_published=TRUE AND deleted_at IS NULL', 'i', $instId),
                'enrollments' => $this->db->count('SELECT COUNT(*) FROM enrollments WHERE institution_id=?', 'i', $instId),
                'pending_receipts' => $this->db->count("SELECT COUNT(*) FROM payment_receipts WHERE institution_id=? AND status='pending'", 'i', $instId),
                'pending_requests' => $this->db->count("SELECT COUNT(*) FROM student_requests WHERE institution_id=? AND status='pending'", 'i', $instId),
            ];
        }
        $db   = Database::getInstance();
        $raw  = $db->fetchOne("CALL sp_dashboard_stats()");
        return $raw ?: [
            'total_users'      => 0,
            'students'         => 0,
            'teachers'         => 0,
            'institutions'     => 0,
            'courses'          => 0,
            'published_courses'=> 0,
            'enrollments'      => 0,
            'pending_receipts' => 0,
            'pending_requests' => 0,
        ];
    }

    public function getAllUsers(): array {
        return $this->users->allWithRoles();
    }

    public function getAllCourses(): array {
        return $this->courses->allWithInstructor();
    }

    // ---- Tab Data Methods ----

    public function getTabData(string $tab): array {
        return match($tab) {
            'institutions' => $this->getInstitutions(),
            'users'        => $this->getAllUsers(),
            'courses'      => $this->getCourses(),
            'enrollments'  => $this->getEnrollments(),
            'announcements'=> $this->getAnnouncements(),
            'receipts'     => $this->getReceipts(),
            'requests'     => $this->getRequests(),
            'logs'         => $this->getActivityLogs(),
            default        => [],
        };
    }

    private function getInstitutions(): array {
        $sql = "SELECT i.institution_id, i.name, i.type, i.email, i.phone,
                i.is_active, i.created_at,
                COALESCE(ms.student_count, 0) AS student_count,
                COALESCE(ms.teacher_count, 0) AS teacher_count,
                COALESCE(ms.total_courses, 0) AS course_count,
                COALESCE(ms.pending_receipts, 0) AS pending_receipts
                FROM institutions i
                LEFT JOIN mv_institution_stats ms ON ms.institution_id=i.institution_id";
        if (Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
            return $this->db->cachedFetchAll(120, $sql . ' ORDER BY i.created_at DESC LIMIT 200');
        }
        return $this->db->fetchAll(
            $sql . ' WHERE i.institution_id=? ORDER BY i.created_at DESC LIMIT 1',
            'i', \Ruya\Tenant\TenantContext::require()
        );
    }

    /**
     * instFilter() — يُرجع [WHERE clause, types, params] لعزل المؤسسة
     * Owner: لا قيود. غيره: مؤسسته فقط.
     */
    private function instFilter(string $alias = ''): array
    {
        if (Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
            return ['', '', []];
        }
        $instId = \Ruya\Tenant\TenantContext::require();
        $col = $alias ? "{$alias}.institution_id" : 'institution_id';
        return ["AND {$col} = ?", 'i', [$instId]];
    }

    private function getCourses(): array {
        [$w, $t, $p] = $this->instFilter('c');
        return $this->db->fetchAll(
            "SELECT c.*, u.username as instructor_name, i.name as inst_name,
             c.cached_enroll_count as enroll_count,
             c.cached_lesson_count as lesson_count
             FROM courses c JOIN users u ON c.instructor_id=u.user_id
             LEFT JOIN institution_users iu ON iu.user_id=c.instructor_id
               AND iu.institution_id=c.institution_id AND iu.role_in_inst='teacher'
             LEFT JOIN institutions i ON c.institution_id=i.institution_id
             WHERE (c.institution_id IS NULL OR iu.user_id IS NOT NULL) {$w}
             ORDER BY c.created_at DESC LIMIT 100",
            $t, ...$p
        );
    }

    private function getEnrollments(): array {
        [$w, $t, $p] = $this->instFilter('c');
        return $this->db->fetchAll(
            "SELECT u.username, u.email, c.title as course_title, e.enrolled_at, e.payment_status
             FROM enrollments e JOIN users u ON e.student_id=u.user_id
             JOIN courses c ON e.course_id=c.course_id
             JOIN institution_users iu ON iu.user_id=e.student_id
               AND iu.institution_id=e.institution_id AND iu.role_in_inst='student'
             WHERE (c.institution_id=e.institution_id OR c.institution_id IS NULL) {$w}
             ORDER BY e.enrolled_at DESC LIMIT 100",
            $t, ...$p
        );
    }

    private function getAnnouncements(): array {
        [$w, $t, $p] = $this->instFilter('a');
        return $this->db->fetchAll(
            "SELECT a.*, u.username as author_name FROM announcements a
             LEFT JOIN users u ON a.author_id=u.user_id
             WHERE 1=1 {$w}
             ORDER BY a.is_pinned DESC, a.post_date DESC LIMIT 50",
            $t, ...$p
        );
    }

    private function getReceipts(): array {
        [$w, $t, $p] = $this->instFilter('pr');
        return $this->db->fetchAll(
            "SELECT pr.*, u.username as student_name, u.email as student_email
             FROM payment_receipts pr JOIN users u ON pr.student_id=u.user_id
             JOIN institution_users iu ON iu.user_id=pr.student_id
               AND iu.institution_id=pr.institution_id AND iu.role_in_inst='student'
             WHERE 1=1 {$w}
             ORDER BY pr.uploaded_at DESC LIMIT 50",
            $t, ...$p
        );
    }

    private function getRequests(): array {
        [$w, $t, $p] = $this->instFilter('sr');
        return $this->db->fetchAll(
            "SELECT sr.*, u.username as student_name
             FROM student_requests sr JOIN users u ON sr.student_id=u.user_id
             JOIN institution_users iu ON iu.user_id=sr.student_id
               AND iu.institution_id=sr.institution_id AND iu.role_in_inst='student'
             WHERE 1=1 {$w}
             ORDER BY sr.created_at DESC LIMIT 50",
            $t, ...$p
        );
    }

    private function getActivityLogs(): array {
        [$w, $t, $p] = $this->instFilter('al');
        return $this->db->fetchAll(
            "SELECT al.*, u.username FROM activity_log al
             LEFT JOIN users u ON al.user_id=u.user_id
             WHERE 1=1 {$w}
             ORDER BY al.created_at DESC LIMIT 100",
            $t, ...$p
        );
    }

}
