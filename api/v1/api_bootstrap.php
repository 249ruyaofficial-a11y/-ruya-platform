<?php
// =====================================================
// api/v1/api_bootstrap.php — API Bootstrap
// يُضمَّن في كل API endpoint
// =====================================================

require_once __DIR__ . '/../../bootstrap.php';
require_once __DIR__ . '/../../src/Http/ApiResponse.php';
require_once __DIR__ . '/../../src/Http/ApiRequest.php';

use Ruya\Http\ApiResponse;
use Ruya\Http\ApiRequest;

// ── Headers ──────────────────────────────────────────
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('API-Version: v1');
header('X-API-Deprecated: false');  // → true عند إطلاق v2

// ── CORS ──────────────────────────────────────────────
$allowedOrigins = defined('ALLOWED_ORIGINS') ? ALLOWED_ORIGINS : ['*'];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array('*', $allowedOrigins) || in_array($origin, $allowedOrigins)) {
    $corsOrigin = in_array('*', $allowedOrigins) ? '*' : $origin;
    header("Access-Control-Allow-Origin: {$corsOrigin}");
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Requested-With, X-CSRF-Token');
header('Access-Control-Max-Age: 86400');

// ── Preflight — exit before auth/throttle ────────────
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ── Global exception handler — always return JSON ────
set_exception_handler(function (\Throwable $e) {
    $isDev = defined('APP_ENV') && APP_ENV !== 'production';
    Logger::error('Unhandled API exception', [
        'message' => $e->getMessage(),
        'file'    => $e->getFile(),
        'line'    => $e->getLine(),
    ]);
    ApiResponse::serverError($isDev ? $e->getMessage() : 'Internal server error');
});

set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline): bool {
    if (!($errno & error_reporting())) return false;
    throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
});

// ── Rate limiting — per IP (before auth) ─────────────
function api_throttle(string $type = 'api'): void {
    $key = RateLimiter::buildEndpointKey($type);
    $rl  = RateLimiter::check($key, $type);
    if ($rl['locked']) {
        ApiResponse::tooManyRequests((int)($rl['retry'] ?? 60));
    }
}

api_throttle('api'); // global IP throttle

// ── Auth ──────────────────────────────────────────────
function api_auth(): array {
    $rawToken = ApiToken::fromRequest();
    if (!$rawToken) {
        ApiResponse::unauthorized('Authentication required — provide Bearer token');
    }
    $user = ApiToken::verify($rawToken);
    if (!$user) {
        ApiResponse::unauthorized('Invalid or expired token');
    }
    $_SESSION['user_id']        = $user['user_id'];
    $_SESSION['role_id']        = $user['role_id'];
    $_SESSION['username']       = $user['username'];
    $_SESSION['institution_id'] = $user['institution_id'] ?? null;
    return $user;
}

// ── Backward-compatible helpers ───────────────────────
// (existingendpoints use api_ok/api_abort — keep them)

function api_ok(mixed $data, string $message = '', int $code = 200): never {
    ApiResponse::ok($data, $message, $code);
}

function api_abort(int $code, string $error, array $extra = []): never {
    http_response_code($code);
    $body = ['success' => false, 'code' => $code, 'error' => $error,
             'meta' => ['timestamp' => gmdate('c'), 'version' => 'v1']];
    if ($extra) $body = array_merge($body, $extra);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

function api_paginate(array $items, int $total, int $page, int $perPage): array {
    $lastPage = $perPage > 0 ? (int)ceil($total / $perPage) : 1;
    return [
        'items'      => $items,
        'pagination' => [
            'total'        => $total,
            'per_page'     => $perPage,
            'current_page' => $page,
            'last_page'    => $lastPage,
            'has_next'     => $page < $lastPage,
            'has_prev'     => $page > 1,
        ],
    ];
}

function api_input(): array {
    $body = file_get_contents('php://input');
    if ($body) {
        $ct   = $_SERVER['CONTENT_TYPE'] ?? '';
        if (str_contains($ct, 'application/json')) {
            $decoded = json_decode($body, true);
            return is_array($decoded) ? $decoded : [];
        }
    }
    return $_POST;
}

function api_get_int(string $key, int $default = 0): int {
    return (int)($_GET[$key] ?? $default);
}

function api_require_method(string ...$methods): void {
    if (!in_array($_SERVER['REQUEST_METHOD'], $methods)) {
        ApiResponse::methodNotAllowed($methods);
    }
}

// Global request object (new style)
$request = new ApiRequest();
