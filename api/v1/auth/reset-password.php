<?php
// =====================================================
// POST /api/v1/auth/reset-password
// Body: { "token": "...", "password": "...", "password_confirmation": "..." }
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';

$request->requireMethod('POST');

$request->validate([
    'token'                 => 'required|min:64',
    'password'              => 'required|min:8',
    'password_confirmation' => 'required',
]);

$token    = $request->str('token', '', 200);
$password = (string)$request->input('password', '');
$confirm  = (string)$request->input('password_confirmation', '');

if ($password !== $confirm) {
    ApiResponse::validation(['password_confirmation' => ['كلمة المرور وتأكيدها غير متطابقين']]);
}

$pwErrors = Security::validatePassword($password);
if ($pwErrors) {
    ApiResponse::validation(['password' => $pwErrors]);
}

$tokenHash = hash('sha256', $token);
$db        = Database::getInstance();

$reset = \\Ruya\\Core\\AuthDatabase::fetchOne(
    "SELECT pr.*, u.user_id, u.email, u.username
     FROM password_resets pr
     JOIN users u ON pr.user_id = u.user_id
     WHERE pr.token_hash = ?
       AND pr.expires_at > NOW()
       AND u.is_active = TRUE
       AND u.deleted_at IS NULL
     LIMIT 1",
    's', $tokenHash
);

if (!$reset) {
    // Constant time — no timing difference between invalid/expired
    Logger::security('PASSWORD_RESET_INVALID_TOKEN', ['hash_prefix' => substr($tokenHash, 0, 8)]);
    ApiResponse::error(400, 'رابط إعادة التعيين غير صالح أو منتهي الصلاحية');
}

$db->transaction(function () use ($db, $reset, $password) {
    // Update password
    $db->query(
        "UPDATE users SET password=?, updated_at=NOW() WHERE user_id=?",
        'si', Auth::hashPassword($password), $reset['user_id']
    );

    // Delete used token
    $db->query("DELETE FROM password_resets WHERE user_id=?", 'i', $reset['user_id']);

    // Invalidate all existing sessions for this user
    $db->query(
        "UPDATE api_tokens SET revoked_at=NOW() WHERE user_id=? AND revoked_at IS NULL",
        'i', $reset['user_id']
    );
});

Logger::security('PASSWORD_RESET_OK', ['user_id' => $reset['user_id']]);
Auth::logActivity('password_reset', 'users', $reset['user_id']);

// Notify via email
Notify::sendEmail(
    $reset['email'],
    'تم تغيير كلمة المرور بنجاح',
    'password_changed',
    ['name' => $reset['username']],
    'high'
);

ApiResponse::ok(null, 'تم تعيين كلمة المرور الجديدة بنجاح. يمكنك تسجيل الدخول الآن.');
