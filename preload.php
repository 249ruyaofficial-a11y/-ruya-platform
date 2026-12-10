<?php
// =====================================================
// preload.php — OPcache Preload Script
// يُحمَّل مرة واحدة عند start الـ PHP-FPM/Apache
// يُسرّع أول request لكل worker بتحميل الـ core مسبقاً
//
// في docker/php.ini:
//   opcache.preload      = /var/www/ruya/preload.php
//   opcache.preload_user = www-data
//
// ملاحظة: لا تضع هنا ملفات تعتمد على runtime state
// (session, DB connection) — فقط class definitions
// =====================================================

$root = dirname(__FILE__);

$preloadFiles = [
    // Core — الأكثر استخداماً
    '/core/Database.php',
    '/core/Auth.php',
    '/core/Security.php',
    '/core/Logger.php',
    '/core/RateLimiter.php',
    '/core/Validator.php',
    '/core/Gate.php',
    '/core/Permissions.php',
    '/core/Middleware.php',
    '/core/Tenant.php',
    '/core/ApiToken.php',
    '/core/Notify.php',
    '/core/SecurityLogger.php',

    // HTTP Layer
    '/src/Http/ApiResponse.php',
    '/src/Http/ApiRequest.php',

    // Models
    '/app/Models/BaseModel.php',
    '/app/Models/UserModel.php',
    '/app/Models/CourseModel.php',
    '/app/Models/ExamModel.php',

    // Controllers
    '/app/Controllers/BaseController.php',
    '/app/Controllers/AdminController.php',
    '/app/Controllers/StudentController.php',
    '/app/Controllers/TeacherController.php',
    '/app/Controllers/ParentController.php',
    '/app/Controllers/InstitutionController.php',

    // Router
    '/src/Router/Router.php',

    // Services
    '/src/Cache/CacheManager.php',
    '/src/Queue/JobQueue.php',
    '/src/Upload/FileUpload.php',
];

$loaded  = 0;
$skipped = 0;

foreach ($preloadFiles as $file) {
    $path = $root . $file;
    if (file_exists($path)) {
        opcache_compile_file($path);
        $loaded++;
    } else {
        $skipped++;
    }
}

// Preload Composer autoloader إذا كان موجوداً
$autoload = $root . '/vendor/autoload.php';
if (file_exists($autoload)) {
    opcache_compile_file($autoload);
}

// سجّل نتيجة الـ preload في error_log
error_log(sprintf(
    '[Ruya Preload] ✅ Loaded: %d files | ⏭ Skipped: %d | Memory: %.1fMB',
    $loaded,
    $skipped,
    memory_get_usage(true) / 1024 / 1024
));
