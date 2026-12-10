<?php
// =====================================================
// POST /api/v1/auth/logout
// Header: Authorization: Bearer <token>
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';

api_require_method('POST');
$user = api_auth();

ApiToken::revokeAll($user['user_id']);

ApiResponse::ok(null, 'تم تسجيل الخروج وإلغاء جميع الـ Tokens');
