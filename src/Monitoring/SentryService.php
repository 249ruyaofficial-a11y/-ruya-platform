<?php
// =====================================================
// src/Monitoring/SentryService.php
// Sentry Error Tracking — يعمل بدون sentry/sdk
// يستخدم Sentry HTTP API مباشرة (لا composer package)
// =====================================================
namespace Ruya\Monitoring;

use Ruya\Core\Logger;

class SentryService
{
    private static bool $initialized = false;
    private static string $dsn   = '';
    private static string $env   = '';

    public static function init(): void
    {
        self::$dsn = $_ENV['SENTRY_DSN'] ?? getenv('SENTRY_DSN') ?: '';
        self::$env = defined('APP_ENV') ? APP_ENV : 'production';

        if (!self::$dsn) return;

        self::$initialized = true;

        // التقاط uncaught exceptions
        $prev = set_exception_handler(function (\Throwable $e) {
            self::captureException($e);
            // استدع الـ handler السابق
            if (is_callable($prev)) ($prev)($e);
        });

        // التقاط PHP errors كـ exceptions
        set_error_handler(function (int $errno, string $errstr, string $file, int $line) {
            if (error_reporting() & $errno) {
                self::captureMessage(
                    "PHP Error [{$errno}]: {$errstr}",
                    'error',
                    ['file' => $file, 'line' => $line]
                );
            }
            return false;
        });
    }

    public static function captureException(\Throwable $e, array $extra = []): ?string
    {
        if (!self::$initialized) return null;

        return self::send([
            'exception' => [
                'values' => [[
                    'type'  => get_class($e),
                    'value' => $e->getMessage(),
                    'stacktrace' => [
                        'frames' => self::buildFrames($e),
                    ],
                ]],
            ],
            'level'   => 'error',
            'extra'   => $extra,
        ]);
    }

    public static function captureMessage(
        string $message,
        string $level = 'info',
        array  $extra = []
    ): ?string {
        if (!self::$initialized) return null;

        return self::send([
            'message' => $message,
            'level'   => $level,
            'extra'   => $extra,
        ]);
    }

    public static function capturePerformance(string $name, float $durationMs): void
    {
        // تسجيل slow transactions
        if ($durationMs > 2000) {  // > 2 ثانية
            self::captureMessage(
                "Slow transaction: {$name} ({$durationMs}ms)",
                'warning',
                ['duration_ms' => $durationMs]
            );
        }
    }

    // ── Internals ─────────────────────────────────────

    private static function send(array $payload): ?string
    {
        if (!self::$dsn || !self::$initialized) return null;

        // Parse DSN: https://key@sentry.io/project
        if (!preg_match('#^https://([^@]+)@([^/]+)/(\d+)$#', self::$dsn, $m)) {
            return null;
        }

        [$_, $key, $host, $projectId] = $m;
        $eventId = str_replace('-', '', bin2hex(random_bytes(16)));
        $url     = "https://{$host}/api/{$projectId}/store/";

        $payload = array_merge($payload, [
            'event_id'   => $eventId,
            'timestamp'  => gmdate('Y-m-d\TH:i:s\Z'),
            'platform'   => 'php',
            'sdk'        => ['name' => 'ruya.php', 'version' => '1.0'],
            'environment'=> self::$env,
            'server_name'=> $_SERVER['SERVER_NAME'] ?? 'unknown',
            'request'    => [
                'url'     => ($_SERVER['REQUEST_SCHEME'] ?? 'https') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? ''),
                'method'  => $_SERVER['REQUEST_METHOD'] ?? 'CLI',
                'headers' => ['User-Agent' => $_SERVER['HTTP_USER_AGENT'] ?? ''],
            ],
            'user' => [
                'id'       => $_SESSION['user_id']  ?? null,
                'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            ],
        ]);

        try {
            $ctx = stream_context_create(['http' => [
                'method'  => 'POST',
                'header'  => implode("\r\n", [
                    "Content-Type: application/json",
                    "X-Sentry-Auth: Sentry sentry_version=7, sentry_key={$key}",
                    "User-Agent: ruya-php/1.0",
                ]),
                'content'         => json_encode($payload),
                'timeout'         => 2,
                'ignore_errors'   => true,
            ]]);

            @file_get_contents($url, false, $ctx);
            return $eventId;
        } catch (\Throwable $e) {
            Logger::error('Sentry send failed', ['err' => $e->getMessage()]);
            return null;
        }
    }

    private static function buildFrames(\Throwable $e): array
    {
        $frames = [];
        foreach ($e->getTrace() as $frame) {
            $frames[] = [
                'filename' => $frame['file'] ?? 'unknown',
                'lineno'   => $frame['line'] ?? 0,
                'function' => ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? ''),
                'in_app'   => str_contains($frame['file'] ?? '', RUYA_ROOT),
            ];
        }
        return array_reverse($frames);
    }
}
