<?php
// =====================================================
// /api/v1/mfa — Two-Factor Authentication API
//
// POST /api/v1/mfa/setup          → init setup (returns QR)
// POST /api/v1/mfa/confirm        → confirm & enable
// POST /api/v1/mfa/verify         → verify OTP after login
// POST /api/v1/mfa/disable        → disable 2FA
// POST /api/v1/mfa/backup-codes   → regenerate backup codes
// GET  /api/v1/mfa/status         → 2FA status للمستخدم الحالي
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';

$action = $_GET['action'] ?? trim(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
$action = basename($action); // setup | confirm | verify | disable | backup-codes | status
$method = $_SERVER['REQUEST_METHOD'];
$input  = api_input();

$svc = new \Ruya\App\Services\MfaService();

// ── GET status ───────────────────────────────────────
if ($action === 'status' && $method === 'GET') {
    $user = api_auth();
    $uid  = (int)$user['user_id'];
    ApiResponse::ok([
        'mfa_enabled' => $svc->isEnabled($uid),
    ], 'حالة التحقق بخطوتين');
}

// ── POST setup ───────────────────────────────────────
if ($action === 'setup' && $method === 'POST') {
    $user   = api_auth();
    $uid    = (int)$user['user_id'];

    if ($svc->isEnabled($uid)) {
        ApiResponse::error(409, 'التحقق بخطوتين مُفعَّل بالفعل');
    }

    $result = $svc->initSetup($uid, $user['email'] ?? '');
    // لا نُعيد الـ secret كاملاً — QR URI يكفي
    ApiResponse::ok([
        'qr_url'       => $result['qr_url'],
        'manual_entry' => $result['manual_entry'],
        'otp_uri'      => $result['otp_uri'],
    ], 'امسح الـ QR Code بتطبيق المصادقة ثم أرسل الكود');
}

// ── POST confirm ─────────────────────────────────────
if ($action === 'confirm' && $method === 'POST') {
    $user = api_auth();
    $uid  = (int)$user['user_id'];
    $code = trim($input['code'] ?? '');

    if (!$code) ApiResponse::validation(['code' => ['الكود مطلوب']]);

    $result = $svc->confirmSetup($uid, $code);

    if (!$result['success']) {
        ApiResponse::error(422, $result['error']);
    }

    ApiResponse::ok([
        'backup_codes' => $result['backup_codes'],
        'message'      => 'احتفظ بهذه الأكواد الاحتياطية في مكان آمن — تُستخدم مرة واحدة فقط',
    ], 'تم تفعيل التحقق بخطوتين');
}

// ── POST verify (بعد login) ───────────────────────────
if ($action === 'verify' && $method === 'POST') {
    // لا يحتاج api_auth() — يستخدم mfa_token
    $mfaToken  = trim($input['mfa_token'] ?? '');
    $code      = trim($input['code'] ?? '');
    $isBackup  = !empty($input['is_backup_code']);

    if (!$mfaToken) ApiResponse::error(400, 'mfa_token مطلوب');
    if (!$code)     ApiResponse::error(400, 'code مطلوب');

    // ── Rate Limiting: منع brute force على OTP ──────
    $rlKey = RateLimiter::buildEndpointKey('otp', substr(hash('sha256', $mfaToken), 0, 16));
    $rl    = RateLimiter::check($rlKey, 'otp');
    if ($rl['locked']) {
        ApiResponse::tooManyRequests((int)$rl['retry']);
    }

    // حل الـ pending session
    $userId = $svc->resolvePendingSession($mfaToken);
    if (!$userId) {
        ApiResponse::error(401, 'الجلسة منتهية أو غير صالحة — أعد تسجيل الدخول');
    }

    // التحقق من الكود أو الـ backup code
    $valid = $isBackup
        ? $svc->verifyBackupCode($userId, $code)
        : $svc->verifyOtp($userId, $code);

    if (!$valid) {
        \Ruya\App\Services\AuditService::log('mfa.verify_failed', 'users', $userId,
            null, null, 'warning');
        ApiResponse::error(422, 'الكود غير صحيح أو منتهي الصلاحية');
    }

    // كود صحيح → إنشاء session كاملة
    $db   = Database::getInstance();
    $user = \\Ruya\\Core\\AuthDatabase::fetchOne(
        "SELECT u.*, r.role_name
         FROM users u JOIN roles r ON r.role_id = u.role_id
         WHERE u.user_id = ? AND u.is_active = TRUE AND u.deleted_at IS NULL",
        'i', $userId
    );

    if (!$user) ApiResponse::error(403, 'الحساب غير نشط');

    session_regenerate_id(true);
    $_SESSION['user_id']      = $user['user_id'];
    $_SESSION['username']     = $user['username'];
    $_SESSION['email']        = $user['email'];
    $_SESSION['role_id']      = $user['role_id'];
    $_SESSION['role_name']    = $user['role_name'];
    $_SESSION['login_time']   = time();
    $_SESSION['_last_active'] = time();
    $_SESSION['mfa_verified'] = true;

    // v18 CRITICAL FIX: institution_id لم يكن يُضبَط هنا إطلاقاً — نفس فئة
    // ثغرة core/ApiToken.php::verify() على مسار إتمام دخول 2FA. نفس منطق
    // core/Auth.php::login() (subquery على institution_users).
    if (in_array((int)$user['role_id'], [ROLE_INSTITUTION, ROLE_TEACHER, ROLE_STUDENT, ROLE_PARENT], true)) {
        $iu = $db->fetchOne(
            "SELECT institution_id FROM institution_users WHERE user_id=? LIMIT 1",
            'i', $user['user_id']
        );
        $_SESSION['institution_id'] = $iu['institution_id'] ?? null;
    }

    \Ruya\Core\Security::storeFingerprint();
    \Ruya\App\Services\AuditService::login($userId);

    ApiResponse::ok([
        'user_id'   => $user['user_id'],
        'username'  => $user['username'],
        'role_id'   => $user['role_id'],
        'role_name' => $user['role_name'],
    ], 'تم تسجيل الدخول بنجاح');
}

// ── POST disable ──────────────────────────────────────
if ($action === 'disable' && $method === 'POST') {
    $user     = api_auth();
    $uid      = (int)$user['user_id'];
    $password = trim($input['password'] ?? '');

    if (!$password) ApiResponse::validation(['password' => ['كلمة المرور مطلوبة']]);

    $result = $svc->disable($uid, $password);
    $result['success']
        ? ApiResponse::ok([], 'تم تعطيل التحقق بخطوتين')
        : ApiResponse::error(422, $result['error']);
}

// ── POST backup-codes ─────────────────────────────────
if ($action === 'backup-codes' && $method === 'POST') {
    $user = api_auth();
    $uid  = (int)$user['user_id'];

    if (!$svc->isEnabled($uid)) {
        ApiResponse::error(409, 'التحقق بخطوتين غير مفعَّل');
    }

    $codes = $svc->regenerateBackupCodes($uid);
    ApiResponse::ok([
        'backup_codes' => $codes,
        'message'      => 'الأكواد القديمة أُلغيت — احتفظ بهذه في مكان آمن',
    ], 'تم توليد أكواد احتياطية جديدة');
}

ApiResponse::notFound('action غير معروف');
