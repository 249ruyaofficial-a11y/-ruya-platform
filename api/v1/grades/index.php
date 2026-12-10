<?php
// =====================================================
// GET  /api/v1/grades   — استعراض الدرجات (paginated)
// POST /api/v1/grades   — إضافة/تحديث درجة
//
// تحسينات N+1:
//   - استبدال implicit JOIN بـ explicit JOIN
//   - دمج parent children query في subquery واحد
//   - إزالة comma-separated FROM (old implicit JOIN style)
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';

use Ruya\Tenant\TenantContext;

$user   = api_auth();
$db     = Database::getInstance();
$roleId = (int)$user['role_id'];
$uid    = (int)$user['user_id'];

// ── GET ──────────────────────────────────────────────
if ($request->isGet()) {
    Gate::authorizeApi('grades.view');

    $page      = $request->page();
    $perPage   = $request->perPage(100, 50);
    $offset    = ($page - 1) * $perPage;
    $studentId = $request->queryInt('student_id');
    $courseId  = $request->queryInt('course_id');
    $type      = $request->queryStr('grade_type', '', 50);

    // ─── Base Query (explicit JOINs بدل comma-style) ───
    $baseFrom = "
        FROM grades g
        INNER JOIN users   u  ON u.user_id   = g.student_id
        INNER JOIN courses c  ON c.course_id  = g.course_id
        INNER JOIN users   t  ON t.user_id   = g.teacher_id
    ";

    $conditions = [];
    $types      = '';
    $params     = [];

    // ── Tenant Isolation ──────────────────────────────
    // Grades مرتبطة بـ courses التي تخص مؤسسة معينة
    // PHASE 2 pattern: TenantContext بدلاً من يدوي
    TenantContext::addScope($conditions, $params, $types, 'g.institution_id');

    // ─── Role-based scoping ───────────────────────────
    switch ($roleId) {

        case ROLE_STUDENT:
            $conditions[] = 'g.student_id = ?';
            $types       .= 'i';
            $params[]     = $uid;
            break;

        case ROLE_TEACHER:
            $conditions[] = 'g.teacher_id = ?';
            $types       .= 'i';
            $params[]     = $uid;
            if ($studentId) {
                $conditions[] = 'g.student_id = ?';
                $types       .= 'i';
                $params[]     = $studentId;
            }
            break;

        case ROLE_PARENT:
            // N+1 Fix: استخدام subquery بدل PHP loop
            // قبل: fetchAll children IDs → loop queries
            // بعد: JOIN مباشر مع parent_student
            $baseFrom    .= "\n INNER JOIN parent_student ps ON ps.student_id = g.student_id
                INNER JOIN institution_users piu ON piu.user_id=ps.parent_id
                    AND piu.institution_id=g.institution_id AND piu.role_in_inst='parent'
                INNER JOIN institution_users siu ON siu.user_id=ps.student_id
                    AND siu.institution_id=g.institution_id AND siu.role_in_inst='student'";
            $conditions[] = 'ps.parent_id = ?';
            $types       .= 'i';
            $params[]     = $uid;
            break;

        default:
            // Admin/Owner/Institution: فلترة اختيارية فقط
            if ($studentId) {
                $conditions[] = 'g.student_id = ?';
                $types       .= 'i';
                $params[]     = $studentId;
            }
    }

    // ─── Optional filters ─────────────────────────────
    if ($courseId) {
        $conditions[] = 'g.course_id = ?';
        $types       .= 'i';
        $params[]     = $courseId;
    }
    if ($type) {
        $conditions[] = 'g.grade_type = ?';
        $types       .= 's';
        $params[]     = $type;
    }

    $whereSQL = $conditions
        ? 'WHERE ' . implode(' AND ', $conditions)
        : '';

    // ─── Single COUNT query ───────────────────────────
    $total = $db->count(
        "SELECT COUNT(*) {$baseFrom} {$whereSQL}",
        $types, ...$params
    );

    if ($total === 0) {
        ApiResponse::paginated([], 0, $page, $perPage);
    }

    // ─── Data query ───────────────────────────────────
    $grades = $db->fetchAll(
        "SELECT
            g.grade_id,
            g.grade_type,
            g.score,
            g.max_score,
            ROUND(g.score / NULLIF(g.max_score, 0) * 100, 1) AS percentage,
            g.grade_letter_computed                           AS grade_letter,
            g.notes,
            g.graded_at,
            u.user_id   AS student_id,
            u.username  AS student_name,
            c.course_id,
            c.title     AS course_title,
            t.user_id   AS teacher_id,
            t.username  AS teacher_name
         {$baseFrom}
         {$whereSQL}
         ORDER BY g.graded_at DESC
         LIMIT ? OFFSET ?",
        $types . 'ii', ...array_merge($params, [$perPage, $offset])
    );

    ApiResponse::paginated($grades, $total, $page, $perPage);
}

// ── POST ─────────────────────────────────────────────
if ($request->isPost()) {
    Gate::authorizeApi('grades.edit');

    $request->validate([
        'student_id' => 'required|numeric',
        'course_id'  => 'required|numeric',
        'grade_type' => 'required|max:50',
        'score'      => 'required|numeric',
        'max_score'  => 'required|numeric',
    ]);

    $studentId = $request->int('student_id');
    $courseId  = $request->int('course_id');
    $gradeType = $request->str('grade_type', '', 50);
    // v18: منع قيمة grade_type تخالف CHECK constraint الفعلي على الجدول
    $allowedGradeTypes = ['exam','midterm','final','quiz','assignment','participation'];
    if (!in_array($gradeType, $allowedGradeTypes, true)) $gradeType = 'exam';
    $score     = $request->float('score');
    $maxScore  = $request->float('max_score', 100.0);
    $notes     = $request->str('notes', '', 500);

    if ($score < 0 || $maxScore <= 0 || $score > $maxScore) {
        ApiResponse::validation(['score' => ['الدرجة يجب أن تكون بين 0 و ' . $maxScore]]);
    }

    $tenantId = TenantContext::id();
    $course = $db->fetchOne(
        "SELECT institution_id, instructor_id FROM courses WHERE course_id=? AND deleted_at IS NULL",
        'i', $courseId
    );
    if (!$course) ApiResponse::notFound('الكورس غير موجود');

    if ($tenantId !== null) {
        try {
            TenantContext::assertOwns((int)($course['institution_id'] ?? 0), 'grades.post');
        } catch (\RuntimeException) {
            ApiResponse::forbidden('ليس لديك صلاحية على هذا الكورس');
        }
    }
    if ($roleId === ROLE_TEACHER && (int)$course['instructor_id'] !== $uid) {
        ApiResponse::forbidden('ليس لديك صلاحية على هذا الكورس');
    }
    $gradeInstId = $course['institution_id'] !== null ? (int)$course['institution_id'] : null;

    // Verify enrollment and membership in the same tenant before writing a grade.
    if ($tenantId !== null) {
        $enrolled = $db->fetchOne(
            "SELECT 1 FROM enrollments e
             JOIN institution_users iu ON iu.user_id=e.student_id
               AND iu.institution_id=e.institution_id AND iu.role_in_inst='student'
             WHERE e.student_id=? AND e.course_id=? AND e.institution_id=? LIMIT 1",
            'iii', $studentId, $courseId, $tenantId
        );
    } else {
        $enrolled = $db->fetchOne(
            'SELECT 1 FROM enrollments WHERE student_id=? AND course_id=? LIMIT 1',
            'ii', $studentId, $courseId
        );
    }
    if (!$enrolled) ApiResponse::validation(['student_id' => ['الطالب غير مسجّل في هذا الكورس']]);

    // UPSERT is scoped to the course's institution in the same transaction.
    $gradeId = $db->transaction(function () use (
        $db, $studentId, $courseId, $uid, $gradeType, $score, $maxScore, $notes, $gradeInstId
    ) {
        $db->query(
            "DELETE FROM grades
             WHERE student_id=? AND course_id=? AND teacher_id=? AND grade_type=?
               AND institution_id IS NOT DISTINCT FROM ?",
            'iiisi', $studentId, $courseId, $uid, $gradeType, $gradeInstId
        );

        $stmt = $db->query(
            "INSERT INTO grades
                (student_id, course_id, teacher_id, institution_id, grade_type, score, max_score, notes)
             VALUES (?,?,?,?,?,?,?,?)
             RETURNING grade_id",
            'iiiisdds',
            $studentId, $courseId, $uid, $gradeInstId, $gradeType, $score, $maxScore, $notes
        );
        $row = $stmt ? $stmt->fetch() : null;
        return $row ? (int)$row['grade_id'] : false;
    });

    if (!$gradeId) {
        ApiResponse::serverError('فشل تسجيل الدرجة');
    }

    // إشعار الطالب بشكل غير متزامن
    Notify::gradePosted($studentId, $gradeType, "{$score}/{$maxScore}");
    Auth::logActivity('grade_added', 'grades', $gradeId);
    \Ruya\App\Services\AuditService::log('grade.edit', 'grades', $gradeId, null, ['score'=>$score,'max_score'=>$maxScore,'type'=>$gradeType]);

    $grade = $db->fetchOne(
        'SELECT * FROM grades WHERE grade_id=? AND institution_id IS NOT DISTINCT FROM ?',
        'ii', $gradeId, $gradeInstId
    );
    ApiResponse::created($grade, 'تم تسجيل الدرجة');
}

ApiResponse::methodNotAllowed(['GET', 'POST']);
