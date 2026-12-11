<?php
// =====================================================
// POST /api/v1/auth/forgot-password
// Body: { "email": "user@example.com" }
// Sends reset link via queue — always returns 200 (no user enumeration)
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';

$request->requireMethod('POST');

$request->validate(['email' => 'required|email']);

$email = strtolower(trim($request->input('email', '')));

// Rate limit: 3 requests per 60 minutes per email/IP
$rlKey = RateLimiter::buildEndpointKey('password_reset', $email);
$rl    = RateLimiter::check($rlKey, 'password_reset');
if ($rl['locked']) {
    // Still return 200 — no user enumeration
    ApiResponse::ok(null, 'إذا كان البريد مسجلاً، ستصلك رسالة إعادة تعيين.');
}

$db   = Database::getInstance();
$user = \\Ruya\\Core\\AuthDatabase::fetchOne(
    "SELECT user_id, username, email FROM users
     WHERE email=? AND is_active=TRUE AND deleted_at IS NULL LIMIT 1",
    's', $email
);

// Always respond the same — no timing leak
if ($user) {
    // Generate secure token — 64 hex chars
    $token     = bin2hex(random_bytes(32));
    $expiresAt = date('Y-m-d H:i:s', time() + 1800); // 30 minutes

    // Store hashed token in DB
    $tokenHash = hash('sha256', $token);
    $db->query(
        "INSERT INTO password_resets (user_id, token_hash, expires_at)
         VALUES (?, ?, ?)
         ON CONFLICT (user_id) DO UPDATE
         SET token_hash=EXCLUDED.token_hash, expires_at=EXCLUDED.expires_at, created_at=NOW()",
        'iss', $user['user_id'], $tokenHash, $expiresAt
    );

    $resetUrl = (defined('APP_URL') ? APP_URL : '') . '/reset-password.php?token=' . $token;

    // Send async via queue
    Notify::sendEmail(
        $user['email'],
        'إعادة تعيين كلمة المرور — منصة رؤية',
        'password_reset',
        [
            'name'      => $user['username'],
            'reset_url' => $resetUrl,
            'expires'   => '30 دقيقة',
        ],
        'high'
    );

    Logger::security('PASSWORD_RESET_REQUESTED', ['user_id' => $user['user_id']]);
    Auth::logActivity('password_reset_request', 'users', $user['user_id']);
}

// Always 200
ApiResponse::ok(null, 'إذا كان البريد الإلكتروني مسجلاً في المنصة، ستصلك رسالة لإعادة تعيين كلمة المرور.');
