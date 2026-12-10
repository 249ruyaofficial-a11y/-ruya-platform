<?php
// =====================================================
// routes.php — All application routes
// Strangler Fig: جميع الصفحات → Controllers ✅
// v15.2: exam + course_detail انتقلا لـ Controllers
// =====================================================
use Ruya\Router\Router;

$router = Router::getInstance();

// ─── Public ───────────────────────────────────────────
$router->any('/',         fn() => require RUYA_ROOT . '/index.php');
$router->any('/login',    fn() => require RUYA_ROOT . '/login.php');
$router->any('/register', fn() => require RUYA_ROOT . '/register.php');
$router->get('/logout',   fn() => require RUYA_ROOT . '/logout.php');

// ─── Admin ✅ ──────────────────────────────────────────
$router->any('/admin', [AdminController::class, 'index'], ['admin']);

// ─── Student ✅ ────────────────────────────────────────
$router->any('/student', [StudentController::class, 'index'], ['student']);

// FIX: exam.php → ExamPageController (إنهاء ازدواجية المسارات)
$router->any('/student/exam/{id}', function(array $p) {
    require_once RUYA_ROOT . '/app/Controllers/ExamPageController.php';
    $_GET['quiz_id'] = $p['id'] ?? 0;
    (new ExamPageController())->index($p);
}, ['student']);

// FIX: course_detail.php → CourseDetailController
$router->any('/student/course/{id}', function(array $p) {
    require_once RUYA_ROOT . '/app/Controllers/CourseDetailController.php';
    $_GET['id'] = $p['id'] ?? 0;
    (new CourseDetailController())->index($p);
}, ['student']);

// المسار العام للكورس (غير مقيّد بـ student فقط)
$router->any('/course/{id}', function(array $p) {
    require_once RUYA_ROOT . '/app/Controllers/CourseDetailController.php';
    $_GET['id'] = $p['id'] ?? 0;
    (new CourseDetailController())->index($p);
}, ['auth']);

// ─── Teacher ✅ ────────────────────────────────────────
$router->any('/teacher', [TeacherController::class, 'index'], ['teacher']);

// ─── Parent ✅ ─────────────────────────────────────────
$router->any('/parent', [ParentController::class, 'index'], ['auth']);

// ─── Institution ✅ ────────────────────────────────────
$router->any('/institution', [InstitutionController::class, 'index'], ['institution']);


// ─── New Phase APIs ────────────────────────────────────

// Auth
$router->post('/api/v1/auth/login',           fn() => require RUYA_ROOT . '/api/v1/auth/login.php');
$router->post('/api/v1/auth/logout',          fn() => require RUYA_ROOT . '/api/v1/auth/logout.php');
$router->get( '/api/v1/auth/me',              fn() => require RUYA_ROOT . '/api/v1/auth/me.php');
$router->post('/api/v1/auth/refresh',         fn() => require RUYA_ROOT . '/api/v1/auth/refresh.php');
$router->post('/api/v1/auth/forgot-password', fn() => require RUYA_ROOT . '/api/v1/auth/forgot-password.php');
$router->post('/api/v1/auth/reset-password',  fn() => require RUYA_ROOT . '/api/v1/auth/reset-password.php');

// Users
$router->any('/api/v1/users',      fn() => require RUYA_ROOT . '/api/v1/users/index.php');
$router->any('/api/v1/users/{id}', fn() => require RUYA_ROOT . '/api/v1/users/index.php');

// Courses
$router->get('/api/v1/courses',       fn() => require RUYA_ROOT . '/api/v1/courses/index.php');
$router->any('/api/v1/courses/{id}',  function(array $p) {
    $_GET['id'] = $p['id'] ?? '';
    require RUYA_ROOT . '/api/v1/courses/show.php';
});

// Grades
$router->any('/api/v1/grades',      fn() => require RUYA_ROOT . '/api/v1/grades/index.php');
$router->any('/api/v1/grades/{id}', fn() => require RUYA_ROOT . '/api/v1/grades/index.php');

// Upload
$router->post('/api/v1/upload', fn() => require RUYA_ROOT . '/api/v1/upload/index.php');

// Notifications
$router->any('/api/v1/notifications',         fn() => require RUYA_ROOT . '/api/v1/notifications/index.php');
$router->get( '/api/v1/notifications/stream', fn() => require RUYA_ROOT . '/api/v1/notifications/stream.php');

// Audit Logs (unified — legacy /api/v1/audit مُزال)
$router->get('/api/v1/audit-logs',
    fn() => require RUYA_ROOT . '/api/v1/audit-logs/index.php');

// Monitor (internal)
$router->get('/api/v1/monitor', fn() => require RUYA_ROOT . '/api/v1/monitor.php');

// RBAC Management
$router->any('/api/v1/rbac', fn() => require RUYA_ROOT . '/api/v1/rbac/index.php');
$router->any('/api/v1/rbac/{path}', function(array $p) {
    $_GET['_path'] = $p['path'] ?? '';
    require RUYA_ROOT . '/api/v1/rbac/index.php';
});

// Backups
$router->any('/api/v1/backups', fn() => require RUYA_ROOT . '/api/v1/backups/index.php');

// Metrics (Prometheus)
$router->get('/api/v1/metrics', fn() => require RUYA_ROOT . '/api/v1/metrics.php');

// Health
$router->get('/api/v1/health', fn() => require RUYA_ROOT . '/api/v1/health.php');

// Search
$router->get('/api/v1/search', fn() => require RUYA_ROOT . '/api/v1/search.php');

// Files (secure serve)
$router->get('/api/v1/files/serve', fn() => require RUYA_ROOT . '/api/v1/files/serve.php');

// ─── 2FA ──────────────────────────────────────────────
$router->get( '/api/v1/mfa/status',    fn() => require RUYA_ROOT . '/api/v1/mfa/index.php');
$router->post('/api/v1/mfa/{action}',  function(array $p) {
    $_GET['action'] = $p['action'] ?? '';
    require RUYA_ROOT . '/api/v1/mfa/index.php';
});

// ─── Admin Health Dashboard ────────────────────────────
$router->get('/admin/health',
    fn() => require RUYA_ROOT . '/views/pages/health_dashboard.php');

// ─── Errors ───────────────────────────────────────────
$router->get('/403', fn() => require RUYA_ROOT . '/views/403.php');

// ─── Webhooks (بدون auth — محمية بـ signature) ────────
$router->post('/api/webhooks/stripe', fn() => require RUYA_ROOT . '/api/webhooks/stripe.php');

// =====================================================
// v18 fix: كان الملف يحتوي على كامل جدول التوجيه مُكرَّراً مرتين تقريباً.
// النسخة المكررة أعادت تسجيل '/api/v1/audit' رغم أنه مُزال أعلاه — إزالة
// النسخة المكررة بالكامل تمنع الرجوع لتلك الثغرة (audit.php بلا عزل مؤسسات).
// =====================================================
