<?php
// =====================================================
// GET  /api/v1/users  — قائمة المستخدمين (admin/owner)
// POST /api/v1/users  — إنشاء مستخدم جديد
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';
require_once __DIR__ . '/../../../app/Models/BaseModel.php';
require_once __DIR__ . '/../../../app/Models/UserModel.php';

use Ruya\Tenant\TenantContext;

$user  = api_auth();
$db    = Database::getInstance();
$users = new UserModel();

// ── GET ──────────────────────────────────────────────
if ($request->isGet()) {
    Gate::authorizeApi('users.view');

    $page    = $request->page();
    $perPage = $request->perPage(100, 20);
    $offset  = ($page - 1) * $perPage;

    $roleFilter   = $request->queryInt('role_id');
    $search       = $request->queryStr('search', '', 100);
    $activeFilter = isset($_GET['is_active']) ? (bool)(int)$_GET['is_active'] : null;
    $instId       = $request->queryInt('institution_id');

    $where  = ['u.deleted_at IS NULL'];
    $types  = '';
    $params = [];

    // ── Tenant Isolation ──────────────────────────────
    // غير Owner/Admin: يرون مستخدمي مؤسستهم فقط
    if (!Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
        $sessionInstId = TenantContext::require();
        $where[] = 'EXISTS (SELECT 1 FROM institution_users iu2 WHERE iu2.user_id=u.user_id AND iu2.institution_id=?)';
        $types  .= 'i';
        $params[] = $sessionInstId;
    } elseif ($instId) {
        // Owner/Admin: فلترة اختيارية بالمؤسسة
        $where[] = 'EXISTS (SELECT 1 FROM institution_users iu WHERE iu.user_id=u.user_id AND iu.institution_id=?)';
        $types  .= 'i';
        $params[] = $instId;
    }
    if ($roleFilter)            { $where[] = 'u.role_id=?';   $types .= 'i'; $params[] = $roleFilter; }
    if ($activeFilter !== null) { $where[] = 'u.is_active=?'; $types .= 'i'; $params[] = (int)$activeFilter; }
    if ($search) {
        // FTS first (migration 017), trigram fallback
        $where[]  = "(u.fts_vector @@ plainto_tsquery('simple',?) OR u.username ILIKE ?)";
        $types   .= 'ss';
        $params[] = $search;
        $params[] = '%' . $search . '%';
    }

    $whereSQL = 'WHERE ' . implode(' AND ', $where);

    $total = $db->count("SELECT COUNT(*) FROM users u $whereSQL", $types, ...$params);
    $rows  = $db->fetchAll(
        "SELECT u.user_id, u.username, u.full_name, u.email, u.role_id, r.role_label,
         u.is_active, u.last_login, u.created_at, u.avatar_url, u.phone
         FROM users u JOIN roles r ON u.role_id=r.role_id
         $whereSQL
         ORDER BY u.created_at DESC LIMIT ? OFFSET ?",
        $types . 'ii', ...array_merge($params, [$perPage, $offset])
    );

    ApiResponse::paginated($rows, $total, $page, $perPage);
}

// ── POST ─────────────────────────────────────────────
if ($request->isPost()) {
    Gate::authorizeApi('users.create');

    $request->validate([
        'username' => 'required|min:2|max:100',
        'email'    => 'required|email',
        'password' => 'required|min:8',
        'role_id'  => 'integer',
    ]);

    $username = $request->str('username', '', 100);
    $email    = filter_var($request->input('email'), FILTER_VALIDATE_EMAIL);
    $password = $request->input('password', '');
    $roleId   = $request->int('role_id', ROLE_STUDENT);

    if (!$email)          ApiResponse::validation(['email' => ['البريد الإلكتروني غير صالح']]);
    $pwErrors = Security::validatePassword($password);
    if ($pwErrors)        ApiResponse::validation(['password' => $pwErrors]);
    if ($users->emailExists($email)) ApiResponse::error(409, 'البريد الإلكتروني مستخدم بالفعل');
    if ($roleId == ROLE_OWNER && !Gate::hasRole(ROLE_OWNER)) {
        ApiResponse::forbidden('لا يمكنك تعيين دور المالك');
    }

    $id   = $users->create([
        'username' => $username,
        'email'    => $email,
        'password' => Auth::hashPassword($password),
        'role_id'  => $roleId,
    ]);

    Notify::welcomeUser($id, $email, $username);
    Auth::logActivity('user_created', 'users', $id);
    \Ruya\App\Services\AuditService::log('users.create', 'users', $id);

    ApiResponse::created($users->findWithRole($id), 'تم إنشاء المستخدم');
}


// ── PUT /api/v1/users/{id} — تعديل مستخدم ──────────
if ($request->isPut() || $request->isMethod('PATCH')) {
    Gate::authorizeApi('users.edit');

    $targetId = $request->routeInt('id', $request->queryInt('id'));
    if (!$targetId) ApiResponse::error(400, 'user_id مطلوب');

    if (!Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
        $tenantId = TenantContext::require();
        $belongs = $db->count('SELECT COUNT(*) FROM institution_users WHERE user_id=? AND institution_id=?', 'ii', $targetId, $tenantId);
        if (!$belongs) ApiResponse::notFound('المستخدم غير موجود');
    }
    $old = $users->find($targetId);
    if (!$old) ApiResponse::notFound('المستخدم غير موجود');

    // Tenant membership was verified before loading the target record.

    // لا يمكن تعديل owner إلا من owner آخر
    if ((int)$old['role_id'] === ROLE_OWNER && !Gate::hasRole(ROLE_OWNER)) {
        ApiResponse::forbidden('لا يمكنك تعديل حساب المالك');
    }

    $data = [];
    if ($v = $request->str('username', '', 100))  $data['username']  = $v;
    if ($v = $request->input('email'))             $data['email']     = filter_var($v, FILTER_VALIDATE_EMAIL) ?: null;
    if (($v = $request->int('role_id')) > 0) {
        // منع Privilege Escalation: فقط Owner يمكنه تعيين دور Owner
        if ($v == ROLE_OWNER && !Gate::hasRole(ROLE_OWNER)) {
            ApiResponse::forbidden('لا يمكنك تعيين دور المالك لأي مستخدم');
        }
        // منع Admin من ترفيع نفسه أو غيره إلى Admin أو فوق (إلا Owner)
        if (in_array($v, [ROLE_OWNER, ROLE_ADMIN], true) && !Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
            ApiResponse::forbidden('لا تملك صلاحية تعيين هذا الدور');
        }
        $data['role_id'] = $v;
    }
    if ($request->input('is_active') !== null) $data['is_active'] = (bool)$request->input('is_active');

    if (empty($data)) ApiResponse::error(400, 'لا توجد بيانات للتحديث');
    if (isset($data['email']) && !$data['email']) ApiResponse::validation(['email' => ['بريد إلكتروني غير صالح']]);

    $users->update($targetId, $data);
    $new = $users->find($targetId);

    \Ruya\App\Services\AuditService::updated('users', $targetId, $old, $new);

    ApiResponse::ok($new, 'تم تحديث المستخدم');
}

// ── DELETE /api/v1/users/{id} — حذف (soft) مستخدم ──
if ($request->isMethod('DELETE')) {
    Gate::authorizeApi('users.delete');

    $targetId = $request->queryInt('id', $request->routeInt('id'));
    if (!$targetId) ApiResponse::error(400, 'user_id مطلوب');

    if (!Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
        $tenantId = TenantContext::require();
        $belongs = $db->count('SELECT COUNT(*) FROM institution_users WHERE user_id=? AND institution_id=?', 'ii', $targetId, $tenantId);
        if (!$belongs) ApiResponse::notFound('المستخدم غير موجود');
    }
    $old = $users->find($targetId);
    if (!$old) ApiResponse::notFound('المستخدم غير موجود');

    if ((int)$old['role_id'] === ROLE_OWNER) {
        ApiResponse::forbidden('لا يمكن حذف حساب المالك');
    }
    if ($targetId === (int)($_SESSION['user_id'] ?? 0)) {
        ApiResponse::forbidden('لا يمكنك حذف حسابك الخاص');
    }

    $users->delete($targetId);  // soft-delete via BaseModel
    \Ruya\App\Services\AuditService::deleted('users', $targetId, $old);

    ApiResponse::ok([], 'تم حذف المستخدم');
}

ApiResponse::methodNotAllowed(['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);
