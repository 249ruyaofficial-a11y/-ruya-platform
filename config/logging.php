<?php
// =====================================================
// config/logging.php — Logging Configuration
// =====================================================

if (!defined('LOG_DIR')) {
    define('LOG_DIR', RUYA_ROOT . '/logs/');
}
define('LOG_APP',        LOG_DIR . 'app.log');
define('LOG_SECURITY',   LOG_DIR . 'security.log');
define('LOG_DB',         LOG_DIR . 'db.log');
define('LOG_QUEUE',      LOG_DIR . 'queue.log');
define('LOG_MAX_SIZE',   10 * 1024 * 1024); // 10MB per file before rotation

// In production: warning+ (captures slow queries, rate limit hits, auth failures)
// In development: debug (all)
define('LOG_LEVEL', match(APP_ENV) {
    'production'  => 'warning',
    'staging'     => 'info',
    default       => 'debug',
});

// Create log directory with secure permissions
if (!is_dir(LOG_DIR)) {
    mkdir(LOG_DIR, 0750, true);
}

// Block direct HTTP access to logs
$htaccessPath = LOG_DIR . '.htaccess';
if (!file_exists($htaccessPath)) {
    file_put_contents($htaccessPath, "Require all denied\n");
}

// Set request ID on each bootstrap
Logger::setRequestId();

// Register global error → Logger bridge (replaces error_log)
set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline): bool {
    if (!($errno & error_reporting())) return false;

    $level = match(true) {
        in_array($errno, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR]) => 'critical',
        in_array($errno, [E_WARNING, E_CORE_WARNING, E_COMPILE_WARNING, E_USER_WARNING])   => 'warning',
        default => 'debug',
    };

    Logger::$level($errstr, [
        'file' => str_replace(RUYA_ROOT, '', $errfile),
        'line' => $errline,
        'errno' => $errno,
    ]);

    return true; // don't bubble to PHP default handler
}, E_ALL);

// Unhandled exceptions
set_exception_handler(function (\Throwable $e): void {
    Logger::critical('Unhandled exception', [
        'exception' => get_class($e),
        'message'   => $e->getMessage(),
        'file'      => str_replace(RUYA_ROOT ?? '', '', $e->getFile()),
        'line'      => $e->getLine(),
    ]);

    // Don't leak details in production
    if (defined('APP_ENV') && APP_ENV === 'production') {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Internal server error'],
            JSON_UNESCAPED_UNICODE);
    } else {
        throw $e;
    }
});
