<?php
namespace Ruya\Core;

// =====================================================
// core/SecurityLogger.php — Security Events DB Logger
// يعمل فقط بعد تنفيذ migration 007
// مستقل عن Logger.php (file-based) — يكمله ولا يُلغيه
// =====================================================

class SecurityLogger {

    private static bool $enabled = false;

    /**
     * تفعيل بعد تنفيذ migration 007
     * استدعِه في bootstrap.php: SecurityLogger::enable();
     */
    public static function enable(): void {
        self::$enabled = true;
    }

    // ---- Public API ----

    public static function loginFail(string $email, string $reason = 'wrong_password'): void {
        self::event('LOGIN_FAIL', 'high', null, ['reason' => $reason]);
        self::failedLogin($email, $reason);
    }

    public static function loginOk(int $userId): void {
        self::event('LOGIN_OK', 'low', $userId);
    }

    public static function csrfFail(string $endpoint): void {
        self::event('CSRF_FAIL', 'high', null, ['endpoint' => $endpoint]);
        self::suspicious('csrf_attack', 8);
    }

    public static function rateLimitHit(string $type, string $endpoint): void {
        self::event('RATE_LIMIT', 'medium', null, ['type' => $type, 'endpoint' => $endpoint]);
        self::suspicious('rapid_requests', 5, ['type' => $type]);
    }

    public static function uploadBlocked(string $reason, ?int $userId = null): void {
        self::event('UPLOAD_BLOCKED', 'high', $userId, ['reason' => $reason]);
    }

    public static function privilegeEscalation(int $userId, string $attempted): void {
        self::event('PRIVILEGE_ESCALATION', 'critical', $userId, ['attempted' => $attempted]);
        self::suspicious('privilege_escalation', 10, ['attempted' => $attempted]);
    }

    // ---- Private Helpers ----

    private static function event(
        string $type,
        string $severity,
        ?int   $userId,
        array  $details = []
    ): void {
        if (!self::$enabled) {
            // fallback إلى file log
            Logger::security($type, array_merge($details, ['uid' => $userId]));
            return;
        }

        try {
            $db = Database::getInstance();
            $db->query(
                "INSERT INTO security_events
                 (event_type, severity, user_id, ip_address, user_agent, endpoint, details)
                 VALUES (?,?,?,?,?,?,?)",
                'sssisss',
                $type,
                $severity,
                $userId,
                RateLimiter::getClientIp(),
                substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
                $_SERVER['REQUEST_URI'] ?? '',
                json_encode($details, JSON_UNESCAPED_UNICODE)
            );
        } catch (\Throwable $e) {
            Logger::error('SecurityLogger::event failed', ['error' => $e->getMessage()]);
        }
    }

    private static function failedLogin(string $email, string $reason): void {
        if (!self::$enabled) return;

        try {
            $db = Database::getInstance();
            $db->query(
                "INSERT INTO failed_logins (email_hash, ip_address, user_agent, reason)
                 VALUES (?,?,?,?)",
                'ssss',
                hash('sha256', strtolower(trim($email))),
                RateLimiter::getClientIp(),
                substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
                $reason
            );
        } catch (\Throwable $e) {
            // لا توقف التطبيق
        }
    }

    private static function suspicious(string $pattern, int $score, array $details = []): void {
        if (!self::$enabled) return;

        try {
            $db = Database::getInstance();
            $db->query(
                "INSERT INTO suspicious_activity (pattern_type, ip_address, user_id, score, details)
                 VALUES (?,?,?,?,?)",
                'ssiis',
                $pattern,
                RateLimiter::getClientIp(),
                $_SESSION['user_id'] ?? null,
                $score,
                json_encode($details, JSON_UNESCAPED_UNICODE)
            );
        } catch (\Throwable $e) {
            // لا توقف التطبيق
        }
    }


    // ---- Integration with Logger.php ----

    /**
     * يُكمل Logger.php ولا يُلغيه:
     * - Logger.php   → ملف JSON Lines (لكل process/worker)
     * - SecurityLogger → DB (للتقارير والـ monitoring dashboard)
     *
     * تأكد من استدعاء SecurityLogger::enable() في bootstrap بعد migration 007
     */
    public static function logSecurityEvent(
        string $type,
        string $severity,
        ?int   $userId = null,
        array  $details = []
    ): void {
        // Always log to file
        Logger::security($type, array_merge($details, ['uid' => $userId, 'sev' => $severity]));

        // Optionally log to DB
        if (self::$enabled) {
            self::event($type, $severity, $userId, $details);
        }
    }
}
