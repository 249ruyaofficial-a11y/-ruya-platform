<?php
// =====================================================
// config/app.php — App Configuration Manager
// Reads from .env via phpdotenv (if available) or
// falls back to environment variables directly.
// =====================================================

// Load .env if phpdotenv is available
if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
    if (class_exists('Dotenv\Dotenv') && file_exists(__DIR__ . '/../.env')) {
        $dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
        $dotenv->safeLoad();
    }
}

// ---- Core App ----
if (!defined('RUYA_ROOT')) define('RUYA_ROOT', dirname(__DIR__));
define('APP_NAME',    $_ENV['APP_NAME']    ?? getenv('APP_NAME')    ?: 'منصة رؤية التعليمية');
define('APP_VERSION', '3.1');
define('APP_ENV',     $_ENV['APP_ENV']     ?? getenv('APP_ENV')     ?: 'development');
define('APP_URL',     $_ENV['APP_URL']     ?? getenv('APP_URL')     ?: 'http://localhost/ruya');
define('APP_EMAIL',   $_ENV['APP_EMAIL']   ?? getenv('APP_EMAIL')   ?: '');
define('APP_HTTPS',   filter_var($_ENV['APP_HTTPS'] ?? getenv('APP_HTTPS') ?: false, FILTER_VALIDATE_BOOLEAN));
define('APP_DEBUG',   filter_var($_ENV['APP_DEBUG'] ?? getenv('APP_DEBUG') ?: false, FILTER_VALIDATE_BOOLEAN)
                      && APP_ENV !== 'production');

// ---- Database (PostgreSQL) ----
define('DB_HOST',     $_ENV['DB_HOST']     ?? getenv('DB_HOST')     ?: 'localhost');
define('DB_PORT',     $_ENV['DB_PORT']     ?? getenv('DB_PORT')     ?: '5432');
define('DB_NAME',     $_ENV['DB_NAME']     ?? getenv('DB_NAME')     ?: 'ruya');
define('DB_USER',     $_ENV['DB_USER']     ?? getenv('DB_USER')     ?: 'ruya_app');
define('DB_PASS',     $_ENV['DB_PASS']     ?? getenv('DB_PASS')     ?: '');
define('DB_AUTH_USER', $_ENV['DB_AUTH_USER'] ?? getenv('DB_AUTH_USER') ?: 'ruya_auth');
define('DB_AUTH_PASS', $_ENV['DB_AUTH_PASS'] ?? getenv('DB_AUTH_PASS') ?: '');
// Production connections must verify the PostgreSQL server certificate.
define('DB_SSLMODE', $_ENV['DB_SSLMODE'] ?? getenv('DB_SSLMODE')
    ?: (APP_ENV === 'production' ? 'verify-full' : 'prefer'));
define('DB_TIMEZONE', $_ENV['DB_TIMEZONE'] ?? getenv('DB_TIMEZONE') ?: 'Asia/Riyadh');
define('DB_SSLROOTCERT', $_ENV['DB_SSLROOTCERT'] ?? getenv('DB_SSLROOTCERT') ?: (RUYA_ROOT . '/config/certs/ca.crt'));

// ---- Security ----
define('RUYA_API_SECRET_RAW', $_ENV['RUYA_API_SECRET'] ?? getenv('RUYA_API_SECRET') ?: '');
define('SESSION_SECRET', $_ENV['SESSION_SECRET'] ?? getenv('SESSION_SECRET') ?: '');

// ---- Session ----
define('SESSION_LIFETIME',     (int)($_ENV['SESSION_LIFETIME']     ?? 7200));
define('SESSION_IDLE_TIMEOUT', (int)($_ENV['SESSION_IDLE_TIMEOUT'] ?? 1800));
define('SESSION_NAME',         'ruya_session');

// ---- Upload ----
// ⚠️  SECURITY: UPLOAD_DIR يجب أن يكون خارج DocumentRoot تماماً.
//     في production: ضع UPLOAD_DIR=/var/www/ruya-data/uploads/ في .env
//     الـ fallback هنا للـ development فقط — لا للإنتاج.
$uploadDir = $_ENV['UPLOAD_DIR'] ?? getenv('UPLOAD_DIR') ?: __DIR__ . '/../storage/uploads/';
define('UPLOAD_DIR',          rtrim($uploadDir, '/') . '/');
define('UPLOAD_MAX_SIZE',     100 * 1024 * 1024);
define('ALLOWED_VIDEO_TYPES', ['video/mp4', 'video/webm', 'video/ogg']);
define('ALLOWED_IMAGE_TYPES', ['image/jpeg', 'image/png', 'image/gif', 'image/webp']);
define('ALLOWED_DOC_TYPES',   ['application/pdf', 'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document']);

// ---- Roles ----
define('ROLE_OWNER',       1);
define('ROLE_ADMIN',       2);
define('ROLE_INSTITUTION', 3);
define('ROLE_TEACHER',     4);
define('ROLE_PARENT',      5);
define('ROLE_STUDENT',     6);

// ---- Gamification ----
define('XP_LESSON_COMPLETE', 10);
define('XP_QUIZ_PASS',       50);
define('XP_COURSE_COMPLETE', 200);

// ---- API ----
define('API_VERSION',        'v1');
define('API_TOKEN_LIFETIME', 86400 * 30);
define('API_RATE_LIMIT',     (int)($_ENV['RATE_LIMIT_API'] ?? getenv('RATE_LIMIT_API') ?: 60));

// ---- CORS ----
$originsRaw = $_ENV['ALLOWED_ORIGINS'] ?? getenv('ALLOWED_ORIGINS') ?: '';
define('ALLOWED_ORIGINS', $originsRaw
    ? array_map('trim', explode(',', $originsRaw))
    : (APP_ENV === 'production' ? [] : ['*'])
);

// ---- CSP ----
$cspReport = $_ENV['CSP_REPORT_URI'] ?? getenv('CSP_REPORT_URI') ?: '';
if ($cspReport) define('APP_CSP_REPORT_URI', $cspReport);

// ---- Production Checks ----
if (APP_ENV === 'production') {
    $issues  = [];
    $fatals  = [];

    if (!DB_PASS || str_contains(DB_PASS, 'CHANGE_ME'))
                                            $fatals[] = 'DB_PASS is empty or still a placeholder';
    if (DB_AUTH_USER !== 'ruya_auth' || !DB_AUTH_PASS || str_contains(DB_AUTH_PASS, 'CHANGE_ME'))
                                            $fatals[] = 'Dedicated ruya_auth credentials are required for isolated identity access';
    if (strlen(RUYA_API_SECRET_RAW) < 32 || str_contains(RUYA_API_SECRET_RAW, 'CHANGE_ME'))
                                            $fatals[] = 'RUYA_API_SECRET is missing, weak, or still a placeholder';
    if (strlen(SESSION_SECRET) < 32 || str_contains(SESSION_SECRET, 'CHANGE_ME'))
                                            $fatals[] = 'SESSION_SECRET is missing, weak, or still a placeholder';
    $redisPassword = $_ENV['REDIS_PASSWORD'] ?? getenv('REDIS_PASSWORD') ?: '';
    if (strlen($redisPassword) < 24 || str_contains($redisPassword, 'CHANGE_ME'))
                                            $fatals[] = 'REDIS_PASSWORD is missing, weak, or still a placeholder';
    if (DB_USER === 'root' || DB_USER === 'postgres')
                                            $fatals[] = 'DB_USER must be a dedicated least-privilege application role';
    if (DB_USER !== 'ruya_app' && !(PHP_SAPI === 'cli' && DB_USER === 'ruya_migrate'))
                                            $fatals[] = 'Runtime DB_USER must be ruya_app; ruya_migrate is allowed only for CLI migrations';
    if (DB_SSLMODE !== 'verify-full')        $fatals[] = 'DB_SSLMODE must be verify-full in production';
    if (!is_readable(DB_SSLROOTCERT))        $fatals[] = 'DB_SSLROOTCERT is missing or unreadable; verified PostgreSQL TLS is required';
    if (!APP_HTTPS)                         $fatals[] = 'APP_HTTPS=false — secure cookies and HSTS require HTTPS';
    if (!filter_var($_ENV['CLAMAV_ENABLED'] ?? getenv('CLAMAV_ENABLED') ?: false, FILTER_VALIDATE_BOOLEAN))
                                            $fatals[] = 'CLAMAV_ENABLED=false — production uploads must be scanned';
    if (!filter_var($_ENV['CLAMAV_FAIL_CLOSED'] ?? getenv('CLAMAV_FAIL_CLOSED') ?: true, FILTER_VALIDATE_BOOLEAN))
                                            $fatals[] = 'CLAMAV_FAIL_CLOSED=false — production uploads must fail closed';
    if (str_contains(UPLOAD_DIR, dirname(__DIR__) . '/'))
                                            $fatals[] = 'UPLOAD_DIR must be outside the application/web root';
    if (!is_dir(UPLOAD_DIR))               $issues[] = 'UPLOAD_DIR does not exist: ' . UPLOAD_DIR;
    if (!is_writable(UPLOAD_DIR))          $issues[] = 'UPLOAD_DIR is not writable: ' . UPLOAD_DIR;

    foreach (array_merge($fatals, $issues) as $msg) {
        error_log('[RUYA ' . (in_array($msg, $fatals) ? 'FATAL' : 'WARN') . '] ' . $msg);
    }

    if (!empty($fatals)) {
        http_response_code(500);
        exit('Server configuration error. Check application logs.');
    }
}

// API_SECRET with safe fallback for dev only
define('API_SECRET', RUYA_API_SECRET_RAW ?: 'dev_secret_NOT_for_production_' . DB_NAME);

// Log dir
$logDir = $_ENV['LOG_DIR'] ?? getenv('LOG_DIR') ?: __DIR__ . '/../logs/';
define('LOG_DIR', rtrim($logDir, '/') . '/');
