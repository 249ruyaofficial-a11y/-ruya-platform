<?php
// =====================================================
// GET  /api/v1/courses        — قائمة الكورسات
// POST /api/v1/courses        — إنشاء كورس جديد
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';
require_once __DIR__ . '/../../../app/Models/BaseModel.php';
require_once __DIR__ . '/../../../app/Models/CourseModel.php';

use Ruya\Tenant\TenantContext;

$user = api_auth();

// ── GET ──────────────────────────────────────────────
if ($request->isGet()) {
    Gate::authorizeApi('courses.view');

    $db      = Database::getInstance();
    $page    = $request->page();
    $perPage = $request->perPage(50, 20);
    $offset  = ($page - 1) * $perPage;

    // فلاتر
    $search    = Security::sanitizeString($_GET['search'] ?? '', 100);
    $category  = Security::sanitizeString($_GET['category'] ?? '', 50);
    $published = isset($_GET['published']) ? (int)$_GET['published'] : null;

    $where  = [];
    $types  = '';
    $params = [];

    // ── Tenant Isolation: scope to current institution ──
    // Owner/Admin يرون كل الكورسات؛ باقي الأدوار: مؤسستهم فقط
    TenantContext::addScope($where, $params, $types, 'c.institution_id');

    // المعلم يرى كورساته فقط
    if ($user['role_id'] == ROLE_TEACHER) {
        $where[]  = 'c.instructor_id=?';
        $types   .= 'i';
        $params[] = $user['user_id'];
    } elseif ($user['role_id'] == ROLE_STUDENT) {
        $where[]  = 'c.is_published=TRUE';
    }

    if ($search) {
        // PostgreSQL FTS: يستخدم GIN index على fts_vector (migration 011)
        // Fallback: trigram ILIKE إذا كان البحث قصيراً
        if (mb_strlen($search) >= 3) {
            $where[]  = "c.fts_vector @@ plainto_tsquery('simple', ?)";
            $types   .= 's';
            $params[] = $search;
        } else {
            $where[]  = '(c.title ILIKE ? OR c.description ILIKE ?)';
            $types   .= 'ss';
            $params[] = "%$search%";
            $params[] = "%$search%";
        }
    }
    if ($category) {
        $where[]  = 'c.category=?';
        $types   .= 's';
        $params[] = $category;
    }
    if ($published !== null && in_array($user['role_id'], [ROLE_OWNER, ROLE_ADMIN, ROLE_TEACHER])) {
        // PostgreSQL BOOLEAN: cast int filter to bool
        $where[]  = 'c.is_published=?';
        $types   .= 'i';
        $params[] = (bool)$published;
    }

    $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $total = $db->count(
        "SELECT COUNT(*) c FROM courses c $whereSQL",
        $types, ...$params
    );

    $courses = $db->fetchAll(
        "SELECT c.course_id, c.title, c.description, c.category, c.level,
         c.price, c.duration_hours, c.is_published, c.certificate_enabled,
         c.created_at,
         u.user_id as instructor_id, u.username as instructor_name,
         c.cached_lesson_count as lesson_count,
         c.cached_enroll_count as enroll_count
         FROM courses c
         JOIN users u ON c.instructor_id=u.user_id
         $whereSQL
         ORDER BY c.created_at DESC
         LIMIT ? OFFSET ?",
        $types . 'ii', ...array_merge($params, [$perPage, $offset])
    );

    ApiResponse::paginated($courses, $total, $page, $perPage);
}

// ── POST ─────────────────────────────────────────────
if ($request->isPost()) {
    Gate::authorizeApi('courses.create');

    $input = $request->all();

    $v = Validator::make($input, [
        'title'       => 'required|min:3|max:200',
        'description' => 'max:3000',
        'price'       => 'numeric',
        'level'       => 'in:مبتدئ,متوسط,متقدم',
    ]);
    if ($v->fails()) ApiResponse::validation($v->errors(), $v->firstError());

    $title = trim($input['title']);
    $desc  = trim($input['description'] ?? '');
    $cat   = trim($input['category'] ?? '');
    $level = in_array($input['level'] ?? '', ['مبتدئ','متوسط','متقدم'])
             ? $input['level'] : 'مبتدئ';
    $price = (float)($input['price'] ?? 0);
    $hours = (float)($input['duration_hours'] ?? 0);
    $cert  = (int)($input['certificate_enabled'] ?? 0);

    // ── Tenant: ربط الكورس بمؤسسة المستخدم الحالية ──
    $courseInstId = null;
    if (!Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
        $courseInstId = TenantContext::require();
    } else {
        // Owner/Admin: يمكنهم تحديد institution_id صراحةً
        $courseInstId = $request->int('institution_id') ?: null;
    }

    $courses = new CourseModel();
    $id      = $courses->create([
        'instructor_id'       => $user['user_id'],
        'institution_id'      => $courseInstId,
        'title'               => Security::sanitizeString($title, 200),
        'description'         => Security::sanitizeString($desc, 3000),
        'category'            => Security::sanitizeString($cat, 100),
        'level'               => $level,
        'price'               => $price,
        'duration_hours'      => $hours,
        'certificate_enabled' => $cert,
        'is_published'        => FALSE,
    ]);

    $course = $courses->findWithDetails($id);
    Auth::logActivity('course_created', 'courses', $id);
    ApiResponse::created($course, 'تم إنشاء الكورس بنجاح');
}

ApiResponse::methodNotAllowed(['GET', 'POST']);
