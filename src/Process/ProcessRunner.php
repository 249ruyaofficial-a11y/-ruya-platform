<?php
// =====================================================
// src/Process/ProcessRunner.php
// PHASE 1 — Centralized System Command Execution
//
// يمنع تنفيذ أوامر النظام خارج هذه الطبقة.
// جميع exec() / shell_exec() تمر من هنا فقط.
//
// الاستخدام:
//   $result = ProcessRunner::run('pg_dump', ['-h', $host, DB_NAME]);
//   if (!$result->success()) throw new \RuntimeException($result->stderr());
// =====================================================
namespace Ruya\Process;

use Ruya\Core\Logger;

final class ProcessResult
{
    public function __construct(
        private readonly int    $exitCode,
        private readonly string $stdout,
        private readonly string $stderr,
        private readonly string $command,
        private readonly float  $durationMs
    ) {}

    public function success(): bool   { return $this->exitCode === 0; }
    public function exitCode(): int   { return $this->exitCode; }
    public function stdout(): string  { return $this->stdout; }
    public function stderr(): string  { return $this->stderr; }
    public function output(): string  { return $this->stdout ?: $this->stderr; }
    public function durationMs(): float { return $this->durationMs; }

    /** إرجاع ملخص للـ audit log */
    public function toArray(): array
    {
        return [
            'exit_code'   => $this->exitCode,
            'success'     => $this->success(),
            'duration_ms' => $this->durationMs,
            'stdout_len'  => strlen($this->stdout),
            'stderr'      => $this->stderr !== '' ? substr($this->stderr, 0, 500) : null,
        ];
    }
}

final class ProcessRunner
{
    /**
     * Whitelist للبرامج المسموح تشغيلها.
     * أي برنامج خارج هذه القائمة سيُرفض فوراً.
     */
    private const ALLOWED_COMMANDS = [
        'pg_dump',
        'pg_restore',
        'psql',
        'gzip',
        'gunzip',
        'tar',
        'aws',
        'pgrep',
    ];

    private const DEFAULT_TIMEOUT = 300; // 5 دقائق
    private const MAX_TIMEOUT     = 3600; // ساعة كحد أقصى

    /**
     * تشغيل أمر نظام بأمان كامل.
     *
     * @param string   $command  اسم البرنامج فقط (بدون مسار أو shell syntax)
     * @param string[] $args     مصفوفة من المعطيات (ستُهرَّب تلقائياً)
     * @param string   $env      متغيرات بيئة إضافية ['KEY' => 'value']
     * @param int      $timeout  ثوانٍ قبل الإيقاف القسري
     * @param string   $context  سياق للـ audit log
     *
     * @throws \InvalidArgumentException إذا كان الأمر غير مسموح به
     * @throws \RuntimeException         إذا انتهت المهلة
     */
    public static function run(
        string $command,
        array  $args    = [],
        array  $env     = [],
        int    $timeout = self::DEFAULT_TIMEOUT,
        string $context = ''
    ): ProcessResult {
        // ── 1. Whitelist Validation ─────────────────────
        $binary = basename($command); // نمنع /usr/bin/../../../bin/sh
        if (!in_array($binary, self::ALLOWED_COMMANDS, true)) {
            Logger::security('PROCESS_RUNNER_BLOCKED_COMMAND', [
                'command' => $command,
                'context' => $context,
                'user_id' => $_SESSION['user_id'] ?? null,
            ]);
            throw new \InvalidArgumentException(
                "الأمر '{$binary}' غير مسموح به في ProcessRunner"
            );
        }

        // ── 2. Sanitize & Build ─────────────────────────
        $timeout = min(max(1, $timeout), self::MAX_TIMEOUT);

        // بناء مصفوفة الأمر الكاملة (proc_open — لا shell interpolation)
        $cmd = array_merge(
            [self::resolveExecutable($binary)],
            array_values(array_map('strval', $args))
        );

        // ── 3. Environment ──────────────────────────────
        $safeEnv = self::buildEnv($env);

        // ── 4. Audit: تسجيل قبل التنفيذ ────────────────
        $auditId = self::auditStart($binary, $context);

        // ── 5. Execute via proc_open ────────────────────
        $descriptors = [
            0 => ['pipe', 'r'],   // stdin
            1 => ['pipe', 'w'],   // stdout
            2 => ['pipe', 'w'],   // stderr
        ];

        $t0      = hrtime(true);
        $process = proc_open($cmd, $descriptors, $pipes, null, $safeEnv);

        if (!is_resource($process)) {
            self::auditEnd($auditId, -1, false, 0);
            throw new \RuntimeException("فشل تشغيل العملية: {$binary}");
        }

        // إغلاق stdin فوراً
        fclose($pipes[0]);

        // قراءة مع timeout
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout   = '';
        $stderr   = '';
        $deadline = microtime(true) + $timeout;
        $timedOut = false;

        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) break;

            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                $timedOut = true;
                break;
            }

            $r = [$pipes[1], $pipes[2]];
            $w = $e = [];
            if (stream_select($r, $w, $e, 0, 200000) > 0) {
                foreach ($r as $stream) {
                    $chunk = fread($stream, 8192);
                    if ($chunk !== false) {
                        if ($stream === $pipes[1]) $stdout .= $chunk;
                        else                       $stderr .= $chunk;
                    }
                }
            }
        }

        // استنزاف ما تبقى
        $stdout .= stream_get_contents($pipes[1]);
        $stderr .= stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode    = proc_close($process);
        $durationMs  = (hrtime(true) - $t0) / 1e6;

        if ($timedOut) {
            self::auditEnd($auditId, -1, false, $durationMs);
            throw new \RuntimeException(
                "انتهت مهلة تنفيذ '{$binary}' ({$timeout}s)"
            );
        }

        // ── 6. Audit: تسجيل بعد التنفيذ ─────────────────
        self::auditEnd($auditId, $exitCode, $exitCode === 0, $durationMs);

        // ── 7. Log slow commands ─────────────────────────
        if ($durationMs > 5000) {
            Logger::warning('ProcessRunner: slow command', [
                'command'     => $binary,
                'duration_ms' => (int)$durationMs,
                'context'     => $context,
            ]);
        }

        if ($exitCode !== 0) {
            Logger::error('ProcessRunner: command failed', [
                'command'  => $binary,
                'exit'     => $exitCode,
                'stderr'   => substr($stderr, 0, 500),
                'context'  => $context,
            ]);
        }

        return new ProcessResult($exitCode, $stdout, $stderr, $binary, $durationMs);
    }

    /**
     * تنفيذ مع التحقق من نجاح الأمر — يرمي exception عند الفشل.
     */
    public static function runOrFail(
        string $command,
        array  $args    = [],
        array  $env     = [],
        int    $timeout = self::DEFAULT_TIMEOUT,
        string $context = ''
    ): ProcessResult {
        $result = self::run($command, $args, $env, $timeout, $context);

        if (!$result->success()) {
            throw new \RuntimeException(
                "فشل '{$command}' (exit {$result->exitCode()}): " .
                substr($result->stderr() ?: $result->stdout(), 0, 300)
            );
        }

        return $result;
    }

    /**
     * تشغيل pipe: cmd1 | cmd2
     * مثال: pg_dump | gzip
     */
    public static function pipe(
        array $command1, array $args1,
        array $command2, array $args2,
        array $env      = [],
        int   $timeout  = self::DEFAULT_TIMEOUT,
        string $context = ''
    ): ProcessResult {
        // تحقق من كلا الأمرين في الـ whitelist
        $bin1 = basename($command1[0] ?? '');
        $bin2 = basename($command2[0] ?? '');

        foreach ([$bin1, $bin2] as $b) {
            if (!in_array($b, self::ALLOWED_COMMANDS, true)) {
                Logger::security('PROCESS_RUNNER_BLOCKED_PIPE', [
                    'command' => $b, 'context' => $context,
                ]);
                throw new \InvalidArgumentException("الأمر '{$b}' غير مسموح به في pipe");
            }
        }

        $safeEnv = self::buildEnv($env);

        $cmd1 = array_merge([self::resolveExecutable($bin1)], array_values(array_map('strval', $args1)));
        $cmd2 = array_merge([self::resolveExecutable($bin2)], array_values(array_map('strval', $args2)));

        // proc_open للأول
        $desc1 = [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']];
        $proc1 = proc_open($cmd1, $desc1, $pipes1, null, $safeEnv);
        fclose($pipes1[0]);

        // proc_open للثاني يأخذ stdout الأول كـ stdin
        $desc2 = [0 => $pipes1[1], 1 => ['pipe','w'], 2 => ['pipe','w']];
        $proc2 = proc_open($cmd2, $desc2, $pipes2, null, $safeEnv);

        if (!is_resource($proc1) || !is_resource($proc2)) {
            if (is_resource($proc1)) proc_terminate($proc1);
            if (is_resource($proc2)) proc_terminate($proc2);
            throw new \RuntimeException("فشل تشغيل pipe: {$bin1} | {$bin2}");
        }

        $t0       = hrtime(true);
        $deadline = microtime(true) + $timeout;
        $stdout   = $stderr = '';

        // انتظار انتهاء الثاني
        while (true) {
            $status = proc_get_status($proc2);
            if (!$status['running']) break;
            if (microtime(true) > $deadline) {
                proc_terminate($proc1, 9);
                proc_terminate($proc2, 9);
                throw new \RuntimeException("انتهت مهلة pipe: {$bin1} | {$bin2}");
            }
            usleep(50000);
        }

        $stdout = stream_get_contents($pipes2[1]);
        $stderr = stream_get_contents($pipes2[2]) . stream_get_contents($pipes1[2]);

        fclose($pipes1[1]);
        fclose($pipes1[2]);
        fclose($pipes2[1]);
        fclose($pipes2[2]);

        $exit1      = proc_close($proc1);
        $exitCode   = proc_close($proc2);
        $durationMs = (hrtime(true) - $t0) / 1e6;

        return new ProcessResult(
            $exitCode === 0 && $exit1 === 0 ? 0 : max($exit1, $exitCode),
            $stdout,
            $stderr,
            "{$bin1}|{$bin2}",
            $durationMs
        );
    }

    // ── Private Helpers ─────────────────────────────

    private static function resolveExecutable(string $binary): string
    {
        // ابحث عن الـ binary في PATH المقيّد
        $paths = ['/usr/bin', '/usr/local/bin', '/bin'];
        foreach ($paths as $dir) {
            $full = $dir . '/' . $binary;
            if (is_executable($full)) return $full;
        }
        // استخدم الاسم المباشر (PATH بيئة النظام)
        return $binary;
    }

    /** بناء متغيرات بيئة آمنة — نُضيف للـ env الحالي لا نستبدله */
    private static function buildEnv(array $extra = []): array
    {
        // قائمة الـ env vars المسموح بتمريرها للـ process
        $allowed = ['HOME', 'PATH', 'USER', 'LANG', 'LC_ALL', 'TZ'];
        $base    = [];
        foreach ($allowed as $k) {
            if (isset($_SERVER[$k])) $base[$k] = $_SERVER[$k];
        }
        // دمج الـ extra (PGPASSWORD و ما شابه)
        return array_merge($base, $extra);
    }

    private static function auditStart(string $command, string $context): ?int
    {
        try {
            $db = \Ruya\Core\Database::getInstance();
            return $db->insert(
                "INSERT INTO process_audit_log (command, context, user_id, started_at)
                 VALUES (?, ?, NULLIF(current_setting('ruya.user_id', true), '0')::integer, NOW())
                 RETURNING log_id",
                'ss', $command, $context
            ) ?: null;
        } catch (\Throwable) {
            return null; // audit failure لا يوقف التنفيذ
        }
    }

    private static function auditEnd(?int $auditId, int $exit, bool $success, float $ms): void
    {
        if (!$auditId) return;
        try {
            $db = \Ruya\Core\Database::getInstance();
            $db->query(
                "UPDATE process_audit_log
                 SET exit_code=?, success=?, duration_ms=?, completed_at=NOW()
                 WHERE log_id=?",
                'ibdi', $exit, $success, $ms, $auditId
            );
        } catch (\Throwable) {}
    }
}
