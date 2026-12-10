<?php
// cli/worker-health.php — Docker healthcheck للـ queue worker
// يتحقق أن الـ worker process يعمل ويعالج jobs

define('RUYA_ROOT', dirname(__DIR__));

// PHASE 1 FIX: استخدام ProcessRunner بدلاً من exec() المباشر
require_once dirname(__DIR__) . '/src/Process/ProcessRunner.php';
use Ruya\Process\ProcessRunner;

try {
    $result = ProcessRunner::run('pgrep', ['-f', 'queue-worker.php'], [], 10, 'worker_health');
    if (!$result->success() || trim($result->stdout()) === '') {
        fwrite(STDERR, "queue-worker.php is not running\n");
        exit(1);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, "Health check failed: " . $e->getMessage() . "\n");
    exit(1);
}

// تحقق أن آخر heartbeat لم يتجاوز 5 دقائق
$heartbeat = sys_get_temp_dir() . '/ruya_worker_heartbeat';
if (file_exists($heartbeat)) {
    $age = time() - filemtime($heartbeat);
    if ($age > 300) {
        fwrite(STDERR, "Worker heartbeat stale: {$age}s ago\n");
        exit(1);
    }
}

echo "OK\n";
exit(0);
