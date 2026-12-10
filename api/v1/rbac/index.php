<?php
// =====================================================
// /api/v1/rbac — RBAC Management API
//
// GET    /api/v1/rbac/roles          — قائمة الأدوار
// POST   /api/v1/rbac/roles          — إنشاء دور جديد
// GET    /api/v1/rbac/permissions    — قائمة الصلاحيات
// POST   /api/v1/rbac/roles/{id}/permissions  — إضافة صلاحية
// DELETE /api/v1/rbac/roles/{id}/permissions  — إزالة صلاحية
// POST   /api/v1/rbac/users/{id}/roles        — إسناد دور لمستخدم
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';

$user = api_auth();
Gate::authorizeApi('system.roles');   // Admin/Owner فقط
api_throttle('admin');                // تحديد معدل عمليات RBAC

$service = \Ruya\Container\Container::getInstance()->make(\Ruya\App\Services\RbacService::class);
$uid     = (int)$user['user_id'];
$method  = $_SERVER['REQUEST_METHOD'];
$path    = trim($_GET['_path'] ?? '', '/');  // يُمرَّر من .htaccess أو Router

// ── GET /rbac/roles ──────────────────────────────────
if ($method === 'GET' && ($path === '' || $path === 'roles')) {
    ApiResponse::ok($service->getRoles(), 'قائمة الأدوار');
}

// ── GET /rbac/permissions ────────────────────────────
if ($method === 'GET' && $path === 'permissions') {
    $perms    = $service->getPermissions();
    $grouped  = [];
    foreach ($perms as $p) {
        $grouped[$p['category']][] = $p;
    }
    ApiResponse::ok($grouped, 'قائمة الصلاحيات');
}

// ── POST /rbac/roles ─────────────────────────────────
if ($method === 'POST' && ($path === '' || $path === 'roles')) {
    $data = api_input();
    $name = trim($data['name'] ?? '');
    $label = trim($data['label_ar'] ?? '');

    if (!$name || !$label) {
        ApiResponse::validation(['name' => ['name وlabel_ar مطلوبان']]);
    }
    if (!preg_match('/^[a-z_]{2,40}$/', $name)) {
        ApiResponse::validation(['name' => ['اسم الدور: حروف انجليزية صغيرة وunderscore فقط']]);
    }

    $result = $service->createRole($name, $label, $uid, $data['parent_id'] ?? null);
    if (!empty($result['success'])) {
        \Ruya\App\Services\AuditService::log('rbac.role.create', 'rbac_roles', $result['role_id'], null, ['name' => $name]);
        ApiResponse::created(['role_name' => $name], $result['message'] ?? 'تم إنشاء الدور');
    }
    ApiResponse::error(409, $result['message'] ?? 'تعذّر إنشاء الدور');
}

// ── POST /rbac/roles/{id}/permissions ────────────────
if ($method === 'POST' && preg_match('#^roles/(\d+)/permissions$#', $path, $m)) {
    $roleId  = (int)$m[1];
    $data    = api_input();
    $permKey = trim($data['permission'] ?? '');
    if (!$permKey) ApiResponse::error(400, 'permission مطلوب');

    $result = $service->assignPermission($roleId, $permKey, $uid);
    if (!empty($result['success'])) {
        \Ruya\App\Services\AuditService::permissionGranted($roleId, $permKey, $uid);
        ApiResponse::ok([], 'تم إضافة الصلاحية');
    }
    ApiResponse::error(404, $result['message'] ?? 'الصلاحية أو الدور غير موجود');
}

// ── DELETE /rbac/roles/{id}/permissions ──────────────
if ($method === 'DELETE' && preg_match('#^roles/(\d+)/permissions$#', $path, $m)) {
    $roleId  = (int)$m[1];
    $data    = api_input();
    $permKey = trim($data['permission'] ?? '');
    if (!$permKey) ApiResponse::error(400, 'permission مطلوب');

    $result = $service->revokePermission($roleId, $permKey);
    $result['success']
        ? ApiResponse::ok([], 'تم إزالة الصلاحية')
        : ApiResponse::error(404, $result['message']);
}

// ── POST /rbac/users/{id}/roles ──────────────────────
if ($method === 'POST' && preg_match('#^users/(\d+)/roles$#', $path, $m)) {
    $targetUserId = (int)$m[1];
    $data         = api_input();
    $roleId       = (int)($data['role_id'] ?? 0);
    $expiresAt    = $data['expires_at'] ?? null;

    if (!$roleId) ApiResponse::error(400, 'role_id مطلوب');

    $result = $service->assignRoleToUser($targetUserId, $roleId, $uid, $expiresAt);
    $result['success']
        ? ApiResponse::ok([], 'تم إسناد الدور للمستخدم')
        : ApiResponse::error(500, 'فشل إسناد الدور');
}

ApiResponse::notFound('مسار غير معروف');
