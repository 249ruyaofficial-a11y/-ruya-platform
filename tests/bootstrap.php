<?php
// =====================================================
// tests/bootstrap.php — Test Bootstrap
// يُحمَّل تلقائياً بواسطة PHPUnit عند كل test run
// =====================================================

if (!defined('RUYA_ROOT')) define('RUYA_ROOT', dirname(__DIR__));
// Let config/app.php define APP_ENV exactly once; default tests to testing.
$_ENV['APP_ENV'] = $_ENV['APP_ENV'] ?? (getenv('APP_ENV') ?: 'testing');
putenv('APP_ENV=' . $_ENV['APP_ENV']);

// ─── Autoload ────────────────────────────────────────
if (file_exists(RUYA_ROOT . '/vendor/autoload.php')) {
    require_once RUYA_ROOT . '/vendor/autoload.php';
} else {
    // Fallback: manual load لبيئات بدون composer
    foreach (glob(RUYA_ROOT . '/core/*.php') as $f) require_once $f;
    foreach (glob(RUYA_ROOT . '/src/**/*.php') as $f) require_once $f;
}

// ─── Backward-compat aliases ─────────────────────────
// يجب تحميلها قبل أي test لأن الـ tests القديمة
// تستخدم \Security و\Auth بدون namespace
require_once RUYA_ROOT . '/core/aliases.php';

// ─── Config ──────────────────────────────────────────
if (file_exists(RUYA_ROOT . '/config/app.php')) {
    require_once RUYA_ROOT . '/config/app.php';
}

// ─── Controllers (for RoutesTest + ControllerTest) ───
$controllerFiles = [
    '/app/Controllers/BaseController.php',
    '/app/Controllers/AdminController.php',
    '/app/Controllers/TeacherController.php',
    '/app/Controllers/StudentController.php',
    '/app/Controllers/ParentController.php',
    '/app/Controllers/InstitutionController.php',
];
foreach ($controllerFiles as $f) {
    $p = RUYA_ROOT . $f;
    if (file_exists($p)) require_once $p;
}

// ─── Models ──────────────────────────────────────────
foreach (['/app/Models/BaseModel.php', '/app/Models/UserModel.php',
          '/app/Models/CourseModel.php'] as $f) {
    $p = RUYA_ROOT . $f;
    if (file_exists($p)) require_once $p;
}

// ─── Session mock ────────────────────────────────────
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}
$_SESSION = [];

// ─── Role constants guard ────────────────────────────
// يتأكد أن الـ constants موجودة حتى في tests بدون DB
foreach ([
    'ROLE_OWNER' => 1, 'ROLE_ADMIN' => 2, 'ROLE_INSTITUTION' => 3,
    'ROLE_TEACHER' => 4, 'ROLE_PARENT' => 5, 'ROLE_STUDENT' => 6,
] as $const => $val) {
    if (!defined($const)) define($const, $val);
}
