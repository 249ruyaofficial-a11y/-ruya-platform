<?php
// =====================================================
// GET    /api/v1/courses/show.php?id=X  — تفاصيل كورس
// PUT    /api/v1/courses/show.php?id=X  — تعديل كورس
// DELETE /api/v1/courses/show.php?id=X  — حذف كورس
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';
require_once __DIR__ . '/../../../app/Models/BaseModel.php';
require_once __DIR__ . '/../../../app/Models/CourseModel.php';

use Ruya\Tenant\TenantContext;

$user     = api_auth();
$courseId = api_get_int('id');
$courses  = new CourseModel();

if (!$courseId) ApiResponse::error(400, 'معرف الكورس مطلوب (?id=X)');

$course = $courses->findWithDetails($courseId);
if (!$course) ApiResponse::notFound('الكورس غير موجود');

// ── Tenant Isolation: تحقق أن الكورس يخص مؤسسة المستخدم ──
if (!Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
    $sessionInstId  = TenantContext::require();
    $courseInstId   = (int)($course['institution_id'] ?? 0);
    if ($courseInstId > 0 && $courseInstId !== $sessionInstId) {
        // كورس من مؤسسة مختلفة: مسموح فقط إذا كان منشوراً (view) - PUT/DELETE مرفوضان
        if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !(bool)($course['is_published'] ?? false)) {
            ApiResponse::notFound('الكورس غير موجود');
        }
    }
}

// ── GET ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    Gate::authorizeApi('courses.view');

    // طالب — يرى الكورس المنشور فقط
    if ($user['role_id'] == ROLE_STUDENT && !$course['is_published']) {
        ApiResponse::forbidden('هذا الكورس غير منشور');
    }

    $db = Database::getInstance();

    // دروس الكورس
    $lessons = $db->fetchAll(
        "SELECT lesson_id, title, type, duration_min, sort_order, is_preview,
         video_url, created_at
         FROM lessons WHERE course_id=? ORDER BY sort_order ASC",
        'i', $courseId
    );

    // إذا كان طالباً، أضف تقدمه
    if ($user['role_id'] == ROLE_STUDENT) {
        $progress = $db->fetchAll(
            "SELECT lesson_id, completed FROM lesson_progress WHERE student_id=?",
            'i', $user['user_id']
        );
        $progressMap = array_column($progress, 'completed', 'lesson_id');
        foreach ($lessons as &$l) {
            $l['completed'] = (bool)($progressMap[$l['lesson_id']] ?? false);
        }
        unset($l);
    }

    ApiResponse::ok(array_merge($course, ['lessons' => $lessons]));
}

// ── PUT ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'PUT') {
    Gate::authorizeApi('courses.edit');
    Gate::authorizeOwnership((int)$course['instructor_id'], 'courses.publish');

    $input   = api_input();
    $allowed = ['title','description','category','level','price','duration_hours',
                'certificate_enabled','is_published'];
    $update  = [];

    foreach ($allowed as $field) {
        if (array_key_exists($field, $input)) {
            $update[$field] = match($field) {
                'price','duration_hours'    => (float)$input[$field],
                'certificate_enabled',
                'is_published'              => (int)$input[$field],
                default                     => Security::sanitizeString((string)$input[$field], 500),
            };
        }
    }

    if (empty($update)) ApiResponse::validation([], 'لم يتم إرسال أي حقل للتعديل');

    $courses->update($courseId, $update);
    ApiResponse::ok($courses->findWithDetails($courseId), 'تم تعديل الكورس');
}

// ── DELETE ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    Gate::authorizeApi('courses.delete');
    Gate::authorizeOwnership((int)$course['instructor_id'], 'courses.delete');

    $db = Database::getInstance();
    // cascade delete داخل transaction — atomic
    $db->transaction(function() use ($db, $courseId, $courses) {
        $db->query("DELETE FROM lesson_progress WHERE lesson_id IN
                    (SELECT lesson_id FROM lessons WHERE course_id=?)", 'i', $courseId);
        $db->query("DELETE FROM lessons    WHERE course_id=?", 'i', $courseId);
        $db->query("DELETE FROM enrollments WHERE course_id=?", 'i', $courseId);
        $courses->delete($courseId);
    });

    ApiResponse::ok(null, 'تم حذف الكورس');
}

ApiResponse::methodNotAllowed();
