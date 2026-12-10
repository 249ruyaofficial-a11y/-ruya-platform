<?php
// =====================================================
// POST /api/v1/auth/refresh
// يجدد الـ token قبل انتهائه بدون إعادة المصادقة
// Header: Authorization: Bearer <current_token>
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';

api_require_method('POST');

// تحقق من الـ token الحالي (حتى لو قارب الانتهاء)
$rawToken = ApiToken::fromRequest();
if (!$rawToken) ApiResponse::unauthorized('Token مطلوب');

$user = ApiToken::verify($rawToken);
if (!$user) ApiResponse::unauthorized('Token منتهي الصلاحية أو غير صالح');

// إلغاء القديم وتوليد جديد
ApiToken::revoke($user['user_id'], $user['name'] ?? 'api');
$newToken  = ApiToken::generate($user['user_id'], $user['name'] ?? 'api');
$expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + API_TOKEN_LIFETIME); // ISO 8601 UTC

Logger::security('API_TOKEN_REFRESH', ['user_id' => $user['user_id']]);

ApiResponse::ok([
    'token'      => $newToken,
    'token_type' => 'Bearer',
    'expires_at' => $expiresAt,
], 'تم تجديد الـ token بنجاح');
