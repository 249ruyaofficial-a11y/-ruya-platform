<?php
// =====================================================
// POST /api/v1/auth/login
// Body: { "email": "...", "password": "..." }
// Returns: { token, user, expires_at }
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';

$request->requireMethod('POST');

$request->validate([
    'email'    => 'required|email',
    'password' => 'required|min:1',
]);

$email    = strtolower(trim($request->input('email', '')));
$password = (string)$request->input('password', '');
$name     = $request->str('token_name', 'api', 50);

// Auth::login() handles: deleted_at check, timing attack, rate limit, session
$result = Auth::login($email, $password);

if (!$result['success']) {
    $retry = RateLimiter::remainingSeconds(RateLimiter::buildKey($email));
    if ($retry > 0) {
        ApiResponse::tooManyRequests((int)$retry);
    }
    Logger::security('API_LOGIN_FAIL', ['email' => $email]);
    ApiResponse::unauthorized($result['error'] ?? 'بيانات الدخول غير صحيحة');
}

$user = $result['user'];
Logger::security('API_LOGIN_OK', ['user_id' => $user['user_id']]);

// Generate API token — separate from session
require_once __DIR__ . '/../../../core/ApiToken.php';
$token     = ApiToken::generate($user['user_id'], $name);
$expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + (defined('API_TOKEN_LIFETIME') ? API_TOKEN_LIFETIME : 86400 * 30));

Auth::logActivity('api_login', 'users', $user['user_id']);
\Ruya\App\Services\AuditService::login((int)$user['user_id']);

ApiResponse::ok([
    'token'      => $token,
    'token_type' => 'Bearer',
    'expires_at' => $expiresAt,
    'user' => [
        'id'          => $user['user_id'],
        'username'    => $user['username'],
        'email'       => $user['email'],
        'role'        => $user['role_name'],
        'role_id'     => $user['role_id'],
        'avatar'      => $user['avatar_url'] ?? null,
        'institution' => $_SESSION['institution_id'] ?? null,
    ],
], 'تم تسجيل الدخول بنجاح');
