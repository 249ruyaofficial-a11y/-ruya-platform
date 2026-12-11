<?php
// =====================================================
// cli/queue-worker.php — Long-Running Queue Worker
// php cli/queue-worker.php [--queue=high,default,low] [--sleep=3] [--max-jobs=0]
// =====================================================
define('RUYA_CLI', true);
require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__) . '/src/Queue/JobQueue.php';

// The trusted CLI worker must see the global queue; each job then switches
// to its signed tenant payload inside JobQueue::process().
\\Ruya\\Tenant\\TenantContext::bypass();

// ---- Parse args ----
$opts    = getopt('', ['queue:', 'sleep:', 'max-jobs:', 'quiet', 'once']);
$queues  = isset($opts['queue']) ? explode(',', $opts['queue']) : ['high', 'default', 'low'];
$sleep   = (int)($opts['sleep'] ?? 3);
$maxJobs = (int)($opts['max-jobs'] ?? 0);  // 0 = unlimited
$quiet   = isset($opts['quiet']);
$once    = isset($opts['once']);           // Process one batch then exit

$queue = \Ruya\Queue\JobQueue::getInstance();
$processed = 0;
$failed    = 0;

log_worker("Worker started | queues: " . implode(',', $queues) . " | PID: " . getmypid());

// ---- Signal handling (Unix) ----
$shutdown = false;
if (function_exists('pcntl_signal')) {
    pcntl_signal(SIGTERM, function() use (&$shutdown) { $shutdown = true; });
    pcntl_signal(SIGINT,  function() use (&$shutdown) { $shutdown = true; });
}

// ---- Main loop ----
while (!$shutdown) {
    // Move due delayed jobs first
    $promoted = \Ruya\Queue\JobQueue::promoteDelayed();
    if ($promoted > 0 && !$quiet) log_worker("Promoted {$promoted} delayed jobs");

    // Try each queue by priority
    $job = null;
    foreach ($queues as $q) {
        $job = \Ruya\Queue\JobQueue::pop(trim($q));
        if ($job) break;
    }

    if ($job) {
        $success = \Ruya\Queue\JobQueue::process($job);
        if ($success) $processed++;
        else $failed++;

        if (!$quiet) {
            $status = $success ? 'OK' : 'FAILED';
            log_worker("[{$status}] {$job['class']} (total: {$processed} ok, {$failed} failed)");
        }

        if ($maxJobs > 0 && ($processed + $failed) >= $maxJobs) {
            log_worker("Max jobs ({$maxJobs}) reached. Exiting.");
            break;
        }

        // Process signals after each job
        if (function_exists('pcntl_signal_dispatch')) pcntl_signal_dispatch();

    } else {
        // No jobs — sleep
        if ($once) break;
        if (!$quiet) log_worker("Idle... sleeping {$sleep}s");
        sleep($sleep);
    }

    if (function_exists('pcntl_signal_dispatch')) pcntl_signal_dispatch();
}

log_worker("Worker stopped | processed: {$processed} | failed: {$failed}");

function log_worker(string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
}
