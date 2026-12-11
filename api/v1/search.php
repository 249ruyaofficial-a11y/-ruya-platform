<?php
// =====================================================
// GET /api/v1/search?q=...&type=courses|users|all
// Full-text Search endpoint
// =====================================================
require_once __DIR__ . '/api_bootstrap.php';

use Ruya\Tenant\TenantContext;

$user = api_auth();
api_throttle('search');   // منع enumeration attacks — أشد من الـ global api limit

$request->requireMethod('GET');

$q     = trim($request->queryStr('q', '', 200));
$type  = $request->queryStr('type', 'all', 20);
$limit = min((int)($request->queryInt('limit') ?: 20), 50);

if (strlen($q) < 2) {
    ApiResponse::error(400, 'الاستعلام يجب أن يكون حرفين على الأقل');
}

$db      = Database::getInstance();
$results = [];
$uid     = (int)$user['user_id'];
$roleId  = (int)$user['role_id'];

// ─── Courses Search ───────────────────────────────────
if (in_array($type, ['all', 'courses'], true)) {

    // PHASE 8 FIX: استخدام TenantContext بدلاً من يدوي
    $tenantWhere  = '';
    // SQL placeholder order: SELECT terms, tenant predicate, WHERE/ORDER terms, LIMIT.
    $tenantParams = [$q, $q];
    $tenantTypes  = 'ss';

    $tenantClause = TenantContext::sqlClause('c.institution_id', 'AND');
    if ($tenantClause['sql']) {
        $tenantWhere  = $tenantClause['sql'];
        array_push($tenantParams, ...$tenantClause['params']);
        $tenantTypes .= $tenantClause['types'];
    }
    array_push($tenantParams, $q, $q, $q, $q, $limit);
    $tenantTypes .= 'ssssi';

    // استراتيجية مزدوجة:
    // 1. Full-text search (tsvector) للتطابق الدلالي
    // 2. Trigram similarity للـ typo-tolerance
    $courses = $db->fetchAll(
        "SELECT
            c.course_id,
            c.title,
            c.description,
            c.category AS subject,
            u.username  AS instructor,
            c.thumbnail_url,
            ts_rank(c.search_vector, plainto_tsquery('arabic', ?)) AS rank_fts,
            similarity(c.title, ?)                                  AS rank_trgm
         FROM courses c
         INNER JOIN users u ON u.user_id = c.instructor_id
         WHERE
            c.is_published  = TRUE
            AND c.deleted_at IS NULL
            {$tenantWhere}
            AND (
                c.search_vector @@ plainto_tsquery('arabic', ?)
                OR
                similarity(c.title, ?) > 0.2
            )
         ORDER BY (
             ts_rank(c.search_vector, plainto_tsquery('arabic', ?)) * 2
             + similarity(c.title, ?)
         ) DESC
         LIMIT ?",
        $tenantTypes, ...$tenantParams
    );

    $results['courses'] = $courses;

    // سجّل البحث للتحليل (غير متزامن — لا يؤثر على الاستجابة)
    try {
        $db->query(
            "INSERT INTO search_log (user_id, query, results_count)
             VALUES (?, ?, ?)",
            'isi', $uid, $q, count($courses)
        );
    } catch (\Throwable) { /* لا نوقف البحث إذا فشل الـ log */ }
}

// ─── Users Search (Admin/Institution فقط) ─────────────
if (in_array($type, ['all', 'users'], true)
    && in_array($roleId, [ROLE_OWNER, ROLE_ADMIN, ROLE_INSTITUTION], true)) {

    // Tenant: Institution يرى مستخدمي مؤسسته فقط
    $userTenantJoin  = '';
    $userTenantWhere = '';
    // SQL placeholder order: SELECT terms, tenant predicate (if any), WHERE/ORDER terms, LIMIT.
    $userTenantParams = [$q, $q];
    $userTenantTypes  = 'ss';

    if (!in_array($roleId, [ROLE_OWNER, ROLE_ADMIN], true)) {
        $sessionInstId = TenantContext::require();
        $userTenantJoin  = 'INNER JOIN institution_users iu ON iu.user_id = u.user_id';
        $userTenantWhere = 'AND iu.institution_id = ?';
        $userTenantParams[] = $sessionInstId;
        $userTenantTypes .= 'i';
    }
    array_push($userTenantParams, $q, $q, $q, $q, min($limit, 20));
    $userTenantTypes .= 'ssssi';

    $users = $db->fetchAll(
        "SELECT
            u.user_id,
            u.username,
            u.email,
            r.role_name,
            similarity(u.username, ?) AS rank_name,
            similarity(u.email, ?)    AS rank_email
         FROM users u
         INNER JOIN roles r ON r.role_id = u.role_id
         {$userTenantJoin}
         WHERE
            u.is_active  = TRUE
            AND u.deleted_at IS NULL
            {$userTenantWhere}
            AND (
                similarity(u.username, ?) > 0.2
                OR
                similarity(u.email, ?)    > 0.2
            )
         ORDER BY GREATEST(similarity(u.username, ?), similarity(u.email, ?)) DESC
         LIMIT ?",
        $userTenantTypes, ...$userTenantParams
    );

    // إخفاء الـ email لغير الـ Admin
    if ($roleId !== ROLE_ADMIN && $roleId !== ROLE_OWNER) {
        $users = array_map(fn($u) => array_merge($u, [
            'email' => substr($u['email'], 0, 2) . '***@***'
        ]), $users);
    }

    $results['users'] = $users;
}

ApiResponse::ok($results, "نتائج البحث عن: {$q}");
