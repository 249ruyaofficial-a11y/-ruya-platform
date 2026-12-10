<?php
// =====================================================
// bootstrap.php — Central Bootstrap
// =====================================================

// Support both direct file access and front-controller
if (!defined('RUYA_ROOT')) {
    define('RUYA_ROOT', __DIR__);
}

// Composer autoloader (when available)
if (file_exists(RUYA_ROOT . '/vendor/autoload.php')) {
    require_once RUYA_ROOT . '/vendor/autoload.php';
}

require_once RUYA_ROOT . '/config/app.php';

// ---- Error Handling ----
if (APP_ENV === 'production') {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    error_reporting(E_ALL);
    ini_set('log_errors', '1');
    set_error_handler(function (int $errno, string $errstr, string $file, int $line): bool {
        Logger::error("PHP Error [{$errno}]: {$errstr}", ['file' => $file, 'line' => $line]);
        return true;
    });
    set_exception_handler(function (Throwable $e): void {
        \Ruya\Core\Logger::error('Uncaught: ' . $e->getMessage(), [
            'file'  => $e->getFile(),
            'line'  => $e->getLine(),
            'trace' => $e->getTraceAsString(),
        ]);
        http_response_code(500);
        $isApi = str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/');
        if ($isApi) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false, 'code' => 500,
                'error'   => 'Internal server error',
            ], JSON_UNESCAPED_UNICODE);
        } else {
            // عرض صفحة 500 المصممة
            $viewPath = RUYA_ROOT . '/views/500.php';
            if (file_exists($viewPath)) {
                require $viewPath;
            } else {
                echo '<html lang="ar" dir="rtl"><body style="font-family:sans-serif;text-align:center;padding:50px"><h2>حدث خطأ. يرجى المحاولة لاحقاً.</h2></body></html>';
            }
        }
        exit;
    });
} else {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
}

// ---- Core Classes (manual load if no composer) ----
$coreFiles = [
    '/config/logging.php',
    '/core/Logger.php',
    '/core/Validator.php',
    '/core/SecurityLogger.php',
    '/core/Database.php',
    '/core/Security.php',
    '/core/RateLimiter.php',
    '/core/Auth.php',
    '/core/Notify.php',
    '/core/Permissions.php',
    '/core/Gate.php',
    '/core/Middleware.php',
    '/core/ApiToken.php',
    '/core/Tenant.php',
    '/core/helpers.php',
];

foreach ($coreFiles as $f) {
    $path = RUYA_ROOT . $f;
    if (file_exists($path)) {
        require_once $path;
    }
}


// ── Sentry Error Tracking (production only) ──────────
if (defined('APP_ENV') && APP_ENV === 'production') {
    require_once RUYA_ROOT . '/src/Monitoring/SentryService.php';
    \Ruya\Monitoring\SentryService::init();
}
// ---- DI Container ──────────────────────────────────
// يُحمَّل بعد autoload مباشرة — قبل أي request handling
require_once RUYA_ROOT . '/src/Container/Container.php';
if (file_exists(RUYA_ROOT . '/config/container.php')) {
    require_once RUYA_ROOT . '/config/container.php';
}

// ---- EventDispatcher — نظام الأحداث المحلي ────────
require_once RUYA_ROOT . '/core/EventDispatcher.php';
if (file_exists(RUYA_ROOT . '/config/events.php')) {
    require_once RUYA_ROOT . '/config/events.php';
}

// ---- Backward-compat aliases (Database → Ruya\Core\Database etc.) ----
// يسمح للكود القديم بالعمل بدون تعديل حتى يُحدَّث تدريجياً
require_once RUYA_ROOT . '/core/aliases.php';

// ---- App Classes (only if no composer autoload) ----
if (!file_exists(RUYA_ROOT . '/vendor/autoload.php')) {
    $appFiles = [
        '/app/Models/BaseModel.php',
        '/app/Models/UserModel.php',
        '/app/Models/CourseModel.php',
        '/app/Models/SubscriptionModel.php',
        '/app/Models/ExamModel.php',
        '/app/Controllers/BaseController.php',
        '/app/Controllers/AdminController.php',
        '/app/Controllers/TeacherController.php',
        '/app/Controllers/StudentController.php',
        '/app/Controllers/ParentController.php',
        '/app/Controllers/InstitutionController.php',
        '/app/Controllers/ExamController.php',
    ];
    foreach ($appFiles as $f) {
        $path = RUYA_ROOT . $f;
        if (file_exists($path) && !class_exists(basename($f, '.php'))) {
            require_once $path;
        }
    }
}

// ---- Security Logger ----
if (APP_ENV === 'production' && class_exists('SecurityLogger')) {
    SecurityLogger::enable();
}

// ---- Session & Security Headers ----
if (class_exists('Auth')) {
    Auth::init();
}

// ---- Rate Limiter Cleanup (2% of requests, no cron needed) ----
if (class_exists('RateLimiter') && mt_rand(1, 50) === 1) {
    RateLimiter::cleanup();
}

// ---- Security Headers (for all web requests) ----
// API endpoints send their own headers via api_bootstrap.php
if (!headers_sent() && php_sapi_name() !== 'cli') {
    if (class_exists('Security')) {
        // FIX ARCH-001: الدالة الصحيحة هي setSecurityHeaders() لا sendHeaders()
        Security::setSecurityHeaders();
    }
}

// ---- Redis Sessions (if configured) ----
$sessionDriver = $_ENV['SESSION_DRIVER'] ?? getenv('SESSION_DRIVER') ?: 'file';
if ($sessionDriver === 'redis' && extension_loaded('redis') && session_status() === PHP_SESSION_NONE) {
    $rHost = $_ENV['REDIS_HOST'] ?? getenv('REDIS_HOST') ?: '127.0.0.1';
    $rPort = $_ENV['REDIS_PORT'] ?? getenv('REDIS_PORT') ?: 6379;
    $rPass = $_ENV['REDIS_PASSWORD'] ?? getenv('REDIS_PASSWORD') ?: '';
    $rAuth = $rPass ? "?auth={$rPass}" : '';
    ini_set('session.save_handler', 'redis');
    ini_set('session.save_path', "tcp://{$rHost}:{$rPort}{$rAuth}");
}

// ---- Request ID for log correlation ----
if (class_exists('Logger')) {
    Logger::setRequestId();
    // Expose request ID as header for tracing
    if (!headers_sent()) {
        header('X-Request-Id: ' . Logger::getRequestId());
    }
}
