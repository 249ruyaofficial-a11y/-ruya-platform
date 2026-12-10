<?php
namespace Ruya\Core;

// =====================================================
// core/RateLimiter.php — Redis-first Rate Limiting
// Falls back to DB if Redis unavailable
// =====================================================

class RateLimiter {

    // إعدادات افتراضية لـ login
    const MAX_ATTEMPTS    = 5;
    const DECAY_MINUTES   = 15;
    const LOCKOUT_MINUTES = 30;

    // إعدادات لكل نوع endpoint
    private static array $configs = [
        'login'          => ['max' => 5,   'decay' => 15,  'lockout' => 30],
        'register'       => ['max' => 3,   'decay' => 60,  'lockout' => 60],
        'password_reset' => ['max' => 3,   'decay' => 60,  'lockout' => 120],
        'otp'            => ['max' => 5,   'decay' => 10,  'lockout' => 60],
        'upload'         => ['max' => 10,  'decay' => 5,   'lockout' => 15],
        'api'            => ['max' => 120, 'decay' => 1,   'lockout' => 5],
        'admin'          => ['max' => 30,  'decay' => 1,   'lockout' => 10],  // RBAC & admin ops
        'search'         => ['max' => 30,  'decay' => 1,   'lockout' => 5],   // منع enumeration
        'export'         => ['max' => 5,   'decay' => 5,   'lockout' => 30],  // منع data dump
        'default'        => ['max' => 20,  'decay' => 10,  'lockout' => 15],
    ];

    private static ?\Redis $redis = null;
    private static bool $redisChecked = false;

    // =============================================
    // Redis connection
    // =============================================

    private static function getRedis(): ?\Redis
    {
        if (self::$redisChecked) return self::$redis;
        self::$redisChecked = true;

        if (!extension_loaded('redis')) return null;

        $host = $_ENV['REDIS_HOST'] ?? getenv('REDIS_HOST') ?: '127.0.0.1';
        $port = (int)($_ENV['REDIS_PORT'] ?? getenv('REDIS_PORT') ?: 6379);
        $pass = $_ENV['REDIS_PASSWORD'] ?? getenv('REDIS_PASSWORD') ?: '';

        try {
            $r = new \Redis();
            if (!$r->connect($host, $port, 1.0)) return null;
            if ($pass && !$r->auth($pass)) return null;
            self::$redis = $r;
            return $r;
        } catch (\Throwable) {
            return null;
        }
    }

    // =============================================
    // Public API
    // =============================================

    public static function buildEndpointKey(string $type, string $extra = ''): string {
        $ip   = self::getClientIp();
        $sess = session_id() ?: '';
        return hash('sha256', "{$type}|{$ip}|{$sess}|{$extra}");
    }

    public static function buildKey(string $email): string {
        $ip = self::getClientIp();
        return hash('sha256', $ip . '|' . strtolower(trim($email)));
    }

    public static function isLocked(string $key, string $type = 'default'): bool {
        $redis = self::getRedis();
        return $redis
            ? self::redisIsLocked($key)
            : self::dbIsLocked($key);
    }

    public static function hit(string $key, string $type = 'default'): int {
        $cfg   = self::$configs[$type] ?? self::$configs['default'];
        $redis = self::getRedis();
        return $redis
            ? self::redisHit($key, $cfg)
            : self::dbHit($key, $cfg);
    }

    public static function check(string $key, string $type = 'default'): array {
        if (self::isLocked($key, $type)) {
            return ['locked' => true, 'retry' => self::remainingSeconds($key)];
        }
        $attempts = self::hit($key, $type);
        return ['locked' => false, 'attempts' => $attempts];
    }

    public static function clearAttempts(string $key): void {
        $redis = self::getRedis();
        if ($redis) {
            $redis->del("rl:{$key}:count", "rl:{$key}:lock");
        } else {
            Database::getInstance()->query(
                "DELETE FROM login_attempts WHERE attempt_key=?", 's', $key
            );
        }
    }

    public static function remainingSeconds(string $key): int {
        $redis = self::getRedis();
        if ($redis) {
            $ttl = $redis->ttl("rl:{$key}:lock");
            return max(0, (int)$ttl);
        }
        $data = Database::getInstance()->fetchOne(
            "SELECT locked_until FROM login_attempts WHERE attempt_key=? LIMIT 1", 's', $key
        );
        if (!$data || !$data['locked_until']) return 0;
        return max(0, (int)(strtotime($data['locked_until']) - time()));
    }

    public static function cleanup(): void {
        // Redis handles TTL natively — only DB needs cleanup
        if (!self::getRedis()) {
            $db = Database::getInstance();
            $db->query(
                "DELETE FROM login_attempts
                 WHERE locked_until IS NULL AND last_attempt < NOW() - (? * INTERVAL '1 minute')",
                'i', self::DECAY_MINUTES
            );
            $db->query(
                "DELETE FROM login_attempts
                 WHERE locked_until IS NOT NULL AND locked_until < NOW() - INTERVAL '1 hour'"
            );
        }
    }

    public static function getClientIp(): string {
        foreach (['HTTP_CF_CONNECTING_IP','HTTP_X_REAL_IP','HTTP_X_FORWARDED_FOR','REMOTE_ADDR'] as $h) {
            if (!empty($_SERVER[$h])) {
                $ip = trim(explode(',', $_SERVER[$h])[0]);
                if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
            }
        }
        return '0.0.0.0';
    }

    // =============================================
    // Redis implementation — atomic INCR + EXPIRE
    // =============================================

    private static function redisIsLocked(string $key): bool
    {
        return (bool)self::$redis->exists("rl:{$key}:lock");
    }

    private static function redisHit(string $key, array $cfg): int
    {
        $r = self::$redis;
        $countKey = "rl:{$key}:count";
        $lockKey  = "rl:{$key}:lock";

        // Atomic increment
        $attempts = $r->incr($countKey);

        // First hit — set expiry window
        if ($attempts === 1) {
            $r->expire($countKey, $cfg['decay'] * 60);
        }

        // Lock if over limit
        if ($attempts >= $cfg['max']) {
            $r->setex($lockKey, $cfg['lockout'] * 60, '1');
        }

        return $attempts;
    }

    // =============================================
    // DB fallback implementation
    // =============================================

    private static function dbIsLocked(string $key): bool
    {
        $db   = Database::getInstance();
        $data = $db->fetchOne(
            "SELECT locked_until FROM login_attempts WHERE attempt_key = ? LIMIT 1", 's', $key
        );
        if (!$data || !$data['locked_until']) return false;
        if (strtotime($data['locked_until']) > time()) return true;
        self::clearAttempts($key);
        return false;
    }

    private static function dbHit(string $key, array $cfg): int
    {
        $db   = Database::getInstance();
        $data = $db->fetchOne(
            "SELECT attempt_id, attempts, first_attempt FROM login_attempts WHERE attempt_key = ? LIMIT 1",
            's', $key
        );

        if (!$data) {
            $db->query(
                "INSERT INTO login_attempts (attempt_key, attempts, first_attempt, last_attempt)
                 VALUES (?, 1, NOW(), NOW())", 's', $key
            );
            return 1;
        }

        $firstAttempt = strtotime($data['first_attempt']);
        if ($firstAttempt !== false && (time() - $firstAttempt) > ($cfg['decay'] * 60)) {
            $db->query(
                "UPDATE login_attempts SET attempts=1, first_attempt=NOW(), last_attempt=NOW(), locked_until=NULL
                 WHERE attempt_key=?", 's', $key
            );
            return 1;
        }

        $newAttempts = $data['attempts'] + 1;
        if ($newAttempts >= $cfg['max']) {
            $db->query(
                "UPDATE login_attempts SET attempts=?, last_attempt=NOW(),
                 locked_until=NOW() + (? * INTERVAL '1 minute')
                 WHERE attempt_key=?",
                'iis', $newAttempts, $cfg['lockout'], $key
            );
        } else {
            $db->query(
                "UPDATE login_attempts SET attempts=?, last_attempt=NOW(), locked_until=NULL WHERE attempt_key=?",
                'is', $newAttempts, $key
            );
        }
        return $newAttempts;
    }
}
