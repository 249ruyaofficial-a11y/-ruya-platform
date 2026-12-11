<?php
namespace Ruya\Core;

// =====================================================
// core/Auth.php - نظام المصادقة والصلاحيات
// =====================================================

class Auth {
    private static ?array $currentUser = null;

    /**
     * تهيئة الجلسة
     */
    public static function init(): void {
        if (session_status() === PHP_SESSION_NONE) {
            ini_set('session.cookie_httponly', '1');
            ini_set('session.cookie_secure',   defined('APP_HTTPS') && APP_HTTPS ? '1' : '0');
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies','1');
            ini_set('session.cookie_samesite', 'Strict');
            ini_set('session.gc_maxlifetime',  (string)SESSION_LIFETIME);
            session_name(SESSION_NAME);
            session_start();
        }
        // تطبيق Security Headers في كل طلب
        if (class_exists('Security')) {
            Security::setSecurityHeaders();
        }
    }

    /**
     * تسجيل الدخول
     */
    public static function login(string $email, string $password): array {
        // --- Input validation قبل أي DB query ---
        $email    = trim(strtolower($email));
        $password = (string)$password;

        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'error' => 'البريد الإلكتروني غير صالح'];
        }
        if (strlen($password) < 1 || strlen($password) > 1000) {
            return ['success' => false, 'error' => 'البريد الإلكتروني أو كلمة المرور غير صحيحة'];
        }

        // --- Rate Limiting ---
        $rlKey = RateLimiter::buildKey($email);

        if (RateLimiter::isLocked($rlKey)) {
            $remaining = ceil(RateLimiter::remainingSeconds($rlKey) / 60);
            return ['success' => false, 'error' => "تم تجاوز الحد المسموح من المحاولات. حاول مرة أخرى بعد {$remaining} دقيقة."];
        }

        $db   = Database::getInstance();
        // تحقق من: is_active AND deleted_at IS NULL معاً
        $user = AuthDatabase::fetchOne(
            "SELECT u.*, r.role_name, r.role_label
             FROM users u JOIN roles r ON u.role_id=r.role_id
             WHERE u.email=?
               AND u.is_active = TRUE
               AND u.deleted_at IS NULL
             LIMIT 1",
            's', $email
        );

        // تأخير ثابت لمنع timing attacks عند عدم وجود المستخدم
        if (!$user) {
            password_verify('dummy_to_prevent_timing_attack', '$2y$12$invalidhashxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx');
        }

        if (!$user || !password_verify($password, $user['password'] ?? '')) {
            $attempts  = RateLimiter::hit($rlKey);
            $remaining = RateLimiter::MAX_ATTEMPTS - $attempts;
            $msg = 'البريد الإلكتروني أو كلمة المرور غير صحيحة';
            if ($remaining > 0 && $remaining <= 2) {
                $msg .= " (تبقى {$remaining} محاولة قبل الحجب المؤقت)";
            }
            Logger::security('LOGIN_FAIL', ['email' => $email, 'attempts' => $attempts]);
            SecurityLogger::loginFail($email, 'wrong_password');
            // Audit: تسجيل فشل الدخول
            try {
                \Ruya\App\Services\AuditService::login(0, false);
            } catch (\Throwable $e) {
                Logger::warning('AuditService::login(fail) threw exception', ['error' => $e->getMessage()]);
            }
            return ['success' => false, 'error' => $msg];
        }

        // ── 2FA Check ──────────────────────────────────
        // إذا كان 2FA مفعَّلاً: لا تُنشئ session الآن
        // أعد pending token — يكمل المستخدم بـ /api/v1/mfa/verify
        try {
            $mfaSvc = new \Ruya\App\Services\MfaService();
            if ($mfaSvc->isEnabled((int)$user['user_id'])) {
                $pendingToken = $mfaSvc->createPendingSession((int)$user['user_id']);
                Logger::security('LOGIN_MFA_REQUIRED', ['user_id' => $user['user_id']]);
                return [
                    'success'        => false,
                    'mfa_required'   => true,
                    'mfa_token'      => $pendingToken,
                    'error'          => 'يتطلب التحقق بخطوتين',
                ];
            }
        } catch (\Throwable $e) {
            // FIX CRITICAL-003: عند فشل MfaService → نرفض الدخول ولا نتجاوز 2FA
            // السلوك القديم "proceeding without 2FA" يُشكّل ثغرة Authentication Bypass
            Logger::error('MfaService check failed — login blocked for security', [
                'user_id' => $user['user_id'] ?? null,
                'error'   => $e->getMessage(),
            ]);
            return [
                'success' => false,
                'error'   => 'تعذّر التحقق من المصادقة الثنائية. حاول لاحقاً أو تواصل مع الدعم.',
            ];
        }
        // ── /2FA Check ─────────────────────────────────

        // نجح — امسح سجل المحاولات
        RateLimiter::clearAttempts($rlKey);

        // تجديد الجلسة لمنع Session Fixation
        session_regenerate_id(true);

        $_SESSION['user_id']             = $user['user_id'];
        $_SESSION['username']            = $user['username'];
        $_SESSION['email']               = $user['email'];
        $_SESSION['role_id']             = $user['role_id'];
        $_SESSION['role_name']           = $user['role_name'];
        $_SESSION['login_time']          = time();
        $_SESSION['_last_active']        = time();
        $_SESSION['_regen_at']           = time();
        // FIX H5: تحميل must_change_password flag
        $_SESSION['must_change_password'] = (bool)($user['must_change_password'] ?? false);

        // Tenant Isolation — جلب institution_id إن كان المستخدم ينتمي لمؤسسة
        if (in_array($user['role_id'], [ROLE_INSTITUTION, ROLE_TEACHER, ROLE_STUDENT, ROLE_PARENT])) {
            $iu = $db->fetchOne(
                "SELECT institution_id FROM institution_users WHERE user_id=? LIMIT 1",
                'i', $user['user_id']
            );
            $_SESSION['institution_id'] = $iu['institution_id'] ?? null;
        }

        // Session Fingerprint — منع Session Hijacking
        Security::storeFingerprint();

        // تحديث آخر دخول + IP
        $ip = RateLimiter::getClientIp();
        $db->query(
            "UPDATE users SET last_login=NOW(), last_ip=? WHERE user_id=?",
            'si', $ip, $user['user_id']
        );

        self::logActivity('login', 'user', $user['user_id']);
        Logger::security('LOGIN_OK', ['user_id' => $user['user_id'], 'role' => $user['role_id']]);
        SecurityLogger::loginOk($user['user_id']);

        // Audit: تسجيل نجاح الدخول + EventDispatcher
        try {
            \Ruya\App\Services\AuditService::login((int)$user['user_id']);
        } catch (\Throwable $e) {
            Logger::warning('AuditService::login(success) threw exception', ['error' => $e->getMessage()]);
        }

        // إطلاق حدث user.login للـ listeners (إشعارات، analytics...)
        \Ruya\Core\EventDispatcher::dispatch('user.login', [
            'user_id'    => (int)$user['user_id'],
            'ip'         => $ip,
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'via_2fa'    => false,
        ]);

        return ['success' => true, 'user' => $user];
    }

    /**
     * تسجيل الخروج
     */
    public static function logout(): void {
        Logger::security('LOGOUT', ['user_id' => $_SESSION['user_id'] ?? 0]);
        $uid = (int)($_SESSION['user_id'] ?? 0);
        self::logActivity('logout', 'user', $uid ?: null);
        if ($uid) {
            try {
                \Ruya\App\Services\AuditService::logout($uid);
            } catch (\Throwable $e) {
                Logger::warning('AuditService::logout threw exception', ['error' => $e->getMessage()]);
            }
            // إطلاق حدث user.logout
            \Ruya\Core\EventDispatcher::dispatch('user.logout', ['user_id' => $uid]);
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $params['path'], $params['domain'],
                $params['secure'], $params['httponly']
            );
        }
        session_destroy();
    }

    /**
     * التحقق من تسجيل الدخول
     */
    public static function check(): bool {
        if (!isset($_SESSION['user_id'])) return false;

        $now = time();

        // 1. انتهاء الجلسة الكلي
        if (isset($_SESSION['login_time']) && ($now - $_SESSION['login_time']) > SESSION_LIFETIME) {
            self::logout();
            return false;
        }

        // 2. Idle Timeout — 30 دقيقة من آخر نشاط
        $idleLimit = defined('SESSION_IDLE_TIMEOUT') ? SESSION_IDLE_TIMEOUT : 1800;
        if (isset($_SESSION['_last_active']) && ($now - $_SESSION['_last_active']) > $idleLimit) {
            self::logout();
            return false;
        }
        $_SESSION['_last_active'] = $now;

        // 3. Session Regeneration دورية — كل 30 دقيقة (منع session riding)
        $regenInterval = 1800;
        if (!isset($_SESSION['_regen_at'])) {
            $_SESSION['_regen_at'] = $now;
        } elseif (($now - $_SESSION['_regen_at']) > $regenInterval) {
            session_regenerate_id(true);
            $_SESSION['_regen_at'] = $now;
        }

        // 4. Fingerprint — منع Session Hijacking
        if (class_exists('Security') && !Security::validateFingerprint()) {
            Logger::security('SESSION_HIJACK_ATTEMPT', ['user_id' => $_SESSION['user_id']]);
            self::logout();
            return false;
        }

        // 5. FIX H5: إجبار تغيير كلمة المرور المؤقتة
        if (!empty($_SESSION['must_change_password'])) {
            $isChangePage = str_contains($_SERVER['REQUEST_URI'] ?? '', '/change-password');
            $isLogout     = str_contains($_SERVER['REQUEST_URI'] ?? '', '/logout');
            if (!$isChangePage && !$isLogout && php_sapi_name() !== 'cli') {
                $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
                header('Location: ' . $base . '/change-password');
                exit;
            }
        }

        return true;
    }

    /**
     * طلب تسجيل الدخول أو التحويل
     */
    public static function require(int ...$roles): void {
        if (!self::check()) {
            header('Location: ' . (defined('APP_BASE_PATH') ? APP_BASE_PATH : '') . '/login?redirect=' . urlencode($_SERVER['REQUEST_URI']));
            exit;
        }
        if (!empty($roles) && !in_array($_SESSION['role_id'], $roles)) {
            http_response_code(403);
            include __DIR__ . '/../views/403.php';
            exit;
        }
    }

    /**
     * المستخدم الحالي
     */
    public static function user(): ?array {
        if (!self::check()) return null;
        if (self::$currentUser === null) {
            $db = Database::getInstance();
            self::$currentUser = $db->fetchOne(
                "SELECT u.*, r.role_name, r.role_label FROM users u
                 JOIN roles r ON u.role_id=r.role_id WHERE u.user_id=?",
                'i', $_SESSION['user_id']
            );
        }
        return self::$currentUser;
    }

    /**
     * التحقق من صلاحية محددة
     */
    public static function can(string $permission): bool {
        $user = self::user();
        if (!$user) return false;
        // PostgreSQL JSONB: permissions column is JSONB after migration 011
        // Fast path: decode once in PHP (already fetched in session)
        $permissions = is_array($user['permissions'])
            ? $user['permissions']
            : json_decode($user['permissions'] ?? '[]', true);
        return in_array('all', $permissions, true) || in_array($permission, $permissions, true);
    }

    /**
     * هل المستخدم مالك أو مدير؟
     */
    public static function isOwnerOrAdmin(): bool {
        return in_array($_SESSION['role_id'] ?? 0, [ROLE_OWNER, ROLE_ADMIN]);
    }

    /**
     * توجيه المستخدم إلى لوحته الصحيحة
     */
    public static function getDashboard(int $roleId): string {
        // Clean paths — compatible with Router and legacy direct access
        $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
        return match($roleId) {
            ROLE_OWNER, ROLE_ADMIN => $base . '/admin',
            ROLE_INSTITUTION       => $base . '/institution',
            ROLE_TEACHER           => $base . '/teacher',
            ROLE_PARENT            => $base . '/parent',
            default                => $base . '/student',
        };
    }

    /**
     * تسجيل النشاط
     */
    public static function logActivity(
        string  $action,
        string  $entityType = '',
        ?int    $entityId   = null,
        array   $extra      = []
    ): void {
        try {
            $db     = Database::getInstance();
            $userId = $_SESSION['user_id'] ?? null;

            // ip_address is VARCHAR(50) in the baseline and partitioned schema.
            // Validate the value before storing it; do not cast it to PostgreSQL INET.
            $rawIp = $_SERVER['REMOTE_ADDR'] ?? '';
            $ip    = filter_var($rawIp, FILTER_VALIDATE_IP) ? $rawIp : null;

            // IPv6 mapped IPv4 مثل ::ffff:1.2.3.4 → نحوّله
            if ($ip && str_starts_with($ip, '::ffff:')) {
                $v4 = substr($ip, 7);
                $ip = filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $v4 : $ip;
            }

            $ua        = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 300);
            $requestId = class_exists('Logger') ? Logger::getRequestId() : null;
            if ($requestId) $extra['request_id'] = $requestId;

            $extraJson = $extra ? json_encode($extra, JSON_UNESCAPED_UNICODE) : '{}';

            // v18 fix: institution_id لم يكن يُسجَّل إطلاقاً رغم أن
            // AdminController::getActivityLogs() يفلتر عليه لأي دور غير
            // Owner — راجع migrations/033_activity_log_partitioning.sql.
            $instId = null;
            if (!empty($_SESSION['user_id'])) {
                $instId = \Ruya\Tenant\TenantContext::id();
            }

            $db->query(
                "INSERT INTO activity_log
                 (user_id, institution_id, action, entity_type, entity_id, ip_address, user_agent, extra_data)
                 VALUES (?,?,?,?,?,?,?,?::jsonb)",
                'iississs',
                $userId, $instId, $action, $entityType, $entityId, $ip, $ua, $extraJson
            );
        } catch (\Throwable $e) {
            // FIX: catch صامتة — سجّل التحذير بدلاً من التجاهل التام
            // نتجنب الـ recursive call إذا Logger نفسه هو السبب
            if (class_exists('Logger') && $action !== 'log_error') {
                try {
                    Logger::warning('Auth::logActivity failed — activity not recorded', [
                        'action'     => $action,
                        'entity'     => $entityType,
                        'entity_id'  => $entityId,
                        'error'      => $e->getMessage(),
                    ]);
                } catch (\Throwable) {
                    // إذا فشل Logger أيضاً لا نفعل شيئاً — أولويتنا عدم كسر الـ app
                }
            }
        }
    }

    /**
     * تشفير كلمة المرور
     */
    public static function hashPassword(string $password): string {
        return password_hash($password, PASSWORD_ARGON2ID, [
            'memory_cost' => 65536, // 64MB
            'time_cost'   => 4,
            'threads'     => 2,
        ]);
    }

    /**
     * CSRF Token
     */
    public static function csrfToken(): string {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /** alias مستخدم في بعض الصفحات */
    public static function generateCsrf(): string {
        return self::csrfToken();
    }

    public static function verifyCsrf(string $token): bool {
        if (empty($token) || empty($_SESSION['csrf_token'])) {
            Logger::security('CSRF_FAIL', ['uri' => $_SERVER['REQUEST_URI'] ?? '']);
            return false;
        }
        $valid = hash_equals($_SESSION['csrf_token'], $token);
        if (!$valid) {
            Logger::security('CSRF_MISMATCH', ['uri' => $_SERVER['REQUEST_URI'] ?? '']);
            SecurityLogger::csrfFail($_SERVER['REQUEST_URI'] ?? '');
        }
        return $valid;
    }
}
