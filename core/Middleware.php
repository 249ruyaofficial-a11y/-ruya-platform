<?php
namespace Ruya\Core;

// =====================================================
// core/Middleware.php — تشغيل Middleware بالتسلسل
// =====================================================

class Middleware {

    /**
     * تشغيل قائمة Middleware بالترتيب
     * كل middleware هو string اسم class أو callable
     *
     * مثال: Middleware::run(['auth', 'role:4', 'permission:courses.create'])
     */
    public static function run(array $middlewares): void {
        foreach ($middlewares as $mw) {
            self::resolve($mw);
        }
    }

    private static function resolve(string $mw): void {
        // auth — يجب أن يكون مسجلاً
        if ($mw === 'auth') {
            if (!Auth::check()) {
                header('Location: ' . (defined('APP_BASE_PATH') ? APP_BASE_PATH : '') . '/login?redirect=' . urlencode($_SERVER['REQUEST_URI']));
                exit;
            }
            return;
        }

        // guest — يجب ألا يكون مسجلاً
        if ($mw === 'guest') {
            if (Auth::check()) {
                header('Location: ' . Auth::getDashboard($_SESSION['role_id']));
                exit;
            }
            return;
        }

        // role:1,2 — يجب أن يكون له أحد هذه الأدوار
        if (str_starts_with($mw, 'role:')) {
            $roles = array_map('intval', explode(',', substr($mw, 5)));
            Gate::requireRole(...$roles);
            return;
        }

        // permission:courses.create — يجب أن يملك الصلاحية
        if (str_starts_with($mw, 'permission:')) {
            $perm = substr($mw, 11);
            Gate::authorize($perm);
            return;
        }

        // throttle:type — Rate limiting per endpoint type
        if (str_starts_with($mw, 'throttle:')) {
            $type   = substr($mw, 9) ?: 'default';
            $uid    = $_SESSION['user_id'] ?? null;
            $extra  = $uid ? (string)$uid : '';
            $rlKey  = RateLimiter::buildEndpointKey($type, $extra);
            $result = RateLimiter::check($rlKey, $type);
            if ($result['locked']) {
                $retry = RateLimiter::remainingSeconds($rlKey);
                if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/')) {
                    http_response_code(429);
                    header('Content-Type: application/json; charset=utf-8');
                    header("Retry-After: {$retry}");
                    echo json_encode(['success'=>false,'code'=>429,'error'=>'حد الطلبات تجاوز الحد المسموح','retry_after'=>$retry], JSON_UNESCAPED_UNICODE);
                } else {
                    http_response_code(429);
                    include RUYA_ROOT . '/views/limit_exceeded.php';
                }
                exit;
            }
            return;
        }

        // https — إعادة توجيه لـ HTTPS في الإنتاج
        if ($mw === 'https') {
            if (defined('APP_HTTPS') && APP_HTTPS && empty($_SERVER['HTTPS'])) {
                $url = 'https://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
                header('Location: ' . $url, true, 301);
                exit;
            }
            return;
        }

        // csrf — التحقق من CSRF في POST
        if ($mw === 'csrf') {
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if (!Auth::verifyCsrf($_POST['csrf_token'] ?? '')) {
                    if (class_exists('SecurityLogger')) SecurityLogger::csrfFail($_SERVER['REQUEST_URI'] ?? '');
                    if (class_exists('Logger')) Logger::security('CSRF_FAIL', ['uri' => $_SERVER['REQUEST_URI'] ?? '', 'ip' => $_SERVER['REMOTE_ADDR'] ?? '']);
                    http_response_code(419);
                    if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/')) {
                        header('Content-Type: application/json; charset=utf-8');
                        echo json_encode(['success'=>false,'code'=>419,'error'=>'CSRF token mismatch','meta'=>['timestamp'=>gmdate('c'),'version'=>'v1']], JSON_UNESCAPED_UNICODE);
                    } else {
                        echo '<!DOCTYPE html><html lang="ar" dir="rtl"><body style="font-family:sans-serif;text-align:center;padding:60px"><h2>طلب غير صالح</h2><p>أعد تحميل الصفحة وحاول مجدداً.</p><a href="javascript:history.back()">رجوع</a></body></html>';
                    }
                    exit;
                }
            }
            return;
        }

        // session_refresh — تجديد وقت الجلسة
        if ($mw === 'session_refresh') {
            if (isset($_SESSION['login_time'])) {
                $_SESSION['login_time'] = time();
            }
            return;
        }

        // Custom class middleware: MyMiddleware::handle()
        if (class_exists($mw) && method_exists($mw, 'handle')) {
            $mw::handle();
            return;
        }

        // Unknown middleware — log and skip
        if (class_exists('Logger')) Logger::warning("Unknown middleware: {$mw}");
    }

    /**
     * Middleware جاهزة لكل دور — تُستخدم في أعلى كل صفحة
     */
    public static function forAdmin(): void {
        self::run(['auth', 'role:' . ROLE_OWNER . ',' . ROLE_ADMIN]);
    }

    public static function forTeacher(): void {
        self::run(['auth', 'role:' . ROLE_TEACHER]);
    }

    public static function forStudent(): void {
        self::run(['auth', 'role:' . ROLE_STUDENT]);
    }

    public static function forParent(): void {
        self::run(['auth', 'role:' . ROLE_PARENT]);
    }

    public static function forInstitution(): void {
        self::run(['auth', 'role:' . ROLE_INSTITUTION]);
    }

    public static function forOwner(): void {
        self::run(['auth', 'role:' . ROLE_OWNER]);
    }

    public static function forAuthenticated(): void {
        self::run(['auth']);
    }


    /**
     * Alias — used by Router middleware system
     */
    public static function requireLogin(): void {
        self::forAuthenticated();
    }

    public static function forGuest(): void {
        self::run(['guest']);
    }
}
