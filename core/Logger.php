<?php
namespace Ruya\Core;

// =====================================================
// core/Logger.php — Structured JSON Logging
// Levels: debug < info < warning < error < critical
// Format: JSON Lines (one JSON object per line)
// =====================================================

class Logger
{
    private const LEVELS = [
        'debug'    => 0,
        'info'     => 1,
        'warning'  => 2,
        'error'    => 3,
        'critical' => 4,
        'security' => 5, // always written regardless of level
    ];

    /** Unique ID per request/CLI run — ties logs together */
    private static string $requestId = '';

    // ════════════════════════════════════════════
    // Public API
    // ════════════════════════════════════════════

    public static function debug(string $msg, array $ctx = []): void
    {
        self::write('debug', defined('LOG_APP') ? LOG_APP : '', $msg, $ctx);
    }

    public static function info(string $msg, array $ctx = []): void
    {
        self::write('info', defined('LOG_APP') ? LOG_APP : '', $msg, $ctx);
    }

    public static function warning(string $msg, array $ctx = []): void
    {
        self::write('warning', defined('LOG_APP') ? LOG_APP : '', $msg, $ctx);
    }

    public static function error(string $msg, array $ctx = []): void
    {
        self::write('error', defined('LOG_APP') ? LOG_APP : '', $msg, $ctx);
    }

    public static function critical(string $msg, array $ctx = []): void
    {
        self::write('critical', defined('LOG_APP') ? LOG_APP : '', $msg, $ctx);
        // Critical also writes to security log
        if (defined('LOG_SECURITY')) {
            self::write('critical', LOG_SECURITY, $msg, $ctx);
        }
    }

    public static function security(string $msg, array $ctx = []): void
    {
        // Security always written regardless of level filter
        self::write('security', defined('LOG_SECURITY') ? LOG_SECURITY : '', $msg, $ctx, force: true);
    }

    public static function db(string $msg, array $ctx = []): void
    {
        if (defined('APP_ENV') && APP_ENV === 'production') return;
        self::write('debug', defined('LOG_DB') ? LOG_DB : '', '[DB] ' . $msg, $ctx);
    }

    public static function exception(\Throwable $e, array $ctx = []): void
    {
        self::error($e->getMessage(), array_merge($ctx, [
            'exception' => get_class($e),
            'file'      => $e->getFile(),
            'line'      => $e->getLine(),
            'trace'     => self::compactTrace($e->getTrace()),
        ]));
    }

    /** Set per-request ID (called in bootstrap) */
    public static function setRequestId(string $id = ''): void
    {
        self::$requestId = $id ?: substr(bin2hex(random_bytes(8)), 0, 16);
    }

    public static function getRequestId(): string
    {
        if (!self::$requestId) self::setRequestId();
        return self::$requestId;
    }

    // ════════════════════════════════════════════
    // Internal
    // ════════════════════════════════════════════

    private static function write(
        string $level,
        string $file,
        string $msg,
        array  $ctx,
        bool   $force = false
    ): void {
        // Level filter
        if (!$force) {
            $minLevel  = self::LEVELS[defined('LOG_LEVEL') ? LOG_LEVEL : 'info'] ?? 1;
            $thisLevel = self::LEVELS[$level] ?? 1;
            if ($thisLevel < $minLevel) return;
        }

        // Build structured entry
        $entry = [
            'ts'         => gmdate('c'),               // ISO 8601 UTC
            'level'      => $level,
            'msg'        => $msg,
            'request_id' => self::getRequestId(),
            'uid'        => self::safeSession('user_id'),
            'ip'         => self::clientIp(),
            'method'     => $_SERVER['REQUEST_METHOD'] ?? (defined('RUYA_CLI') ? 'CLI' : '-'),
            'uri'        => self::safeUri(),
        ];

        // Merge context — filter secrets
        if ($ctx) {
            $entry['ctx'] = self::filterSecrets($ctx);
        }

        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

        // Write to file
        if ($file) {
            self::rotate($file);
            @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
        }

        // Also write critical/security to stderr in CLI
        if (defined('RUYA_CLI') && in_array($level, ['error', 'critical', 'security'])) {
            fwrite(STDERR, $line);
        }
    }

    private static function rotate(string $file): void
    {
        $max = defined('LOG_MAX_SIZE') ? LOG_MAX_SIZE : 10 * 1024 * 1024; // 10MB
        if (file_exists($file) && filesize($file) > $max) {
            rename($file, $file . '.' . date('Ymd-His') . '.gz.old');
        }
    }

    private static function safeSession(string $key): mixed
    {
        try {
            return session_status() === PHP_SESSION_ACTIVE
                ? ($_SESSION[$key] ?? null)
                : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function safeUri(): string
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        // Strip query params containing sensitive data
        return strtok($uri, '?') ?: '-';
    }

    private static function clientIp(): string
    {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'REMOTE_ADDR'] as $h) {
            if (!empty($_SERVER[$h])) {
                $ip = trim(explode(',', $_SERVER[$h])[0]);
                if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
            }
        }
        return '0.0.0.0';
    }

    /** Compact stack trace — first 5 frames, no args */
    private static function compactTrace(array $trace): array
    {
        return array_map(fn($f) => [
            'file' => isset($f['file']) ? str_replace(RUYA_ROOT ?? '', '', $f['file']) : '[internal]',
            'line' => $f['line'] ?? 0,
            'fn'   => ($f['class'] ?? '') . ($f['type'] ?? '') . ($f['function'] ?? ''),
        ], array_slice($trace, 0, 5));
    }

    /** Remove passwords/tokens from context */
    private static function filterSecrets(array $ctx): array
    {
        $redacted = ['password', 'token', 'secret', 'key', 'auth', 'credit_card', 'cvv', 'pin'];
        array_walk_recursive($ctx, function (&$v, $k) use ($redacted) {
            if (is_string($k)) {
                foreach ($redacted as $r) {
                    if (str_contains(strtolower($k), $r)) { $v = '[REDACTED]'; break; }
                }
            }
        });
        return $ctx;
    }
}
