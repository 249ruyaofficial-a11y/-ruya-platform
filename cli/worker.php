<?php
// =====================================================
// cli/worker.php — CLI Entry Point
// php cli/worker.php <command>
// =====================================================

define('RUYA_CLI', true);
require_once dirname(__DIR__) . '/bootstrap.php';

// Trusted maintenance/queue commands operate across institutions explicitly.
\\Ruya\\Tenant\\TenantContext::bypass();

$command = $argv[1] ?? 'help';

switch ($command) {
    case 'refresh-mv':    cmd_refresh_mv(); break;
    case 'process-queue': cmd_process_queue(); break;
    case 'cleanup':       cmd_cleanup(); break;
    case 'health':        cmd_health(); break;
    default:              cmd_help();
}

function cmd_refresh_mv(): void {
    require_once dirname(__DIR__) . '/src/Queue/Jobs/RefreshMaterializedViewsJob.php';
    \Ruya\Tenant\TenantContext::withoutScope(static function (): void {
        $job = new \Ruya\Queue\Jobs\RefreshMaterializedViewsJob();
        $job->handle(['_tenant_scope' => 'global'], Database::getInstance());
    });
    echo date('[Y-m-d H:i:s]') . " MV refresh done\n";
}

function cmd_process_queue(): void {
    global $argv;
    require_once dirname(__DIR__) . '/src/Queue/JobQueue.php';
    $queue     = \Ruya\Queue\JobQueue::getInstance();
    $limit     = (int)($argv[2] ?? 50);
    $processed = 0;
    while ($processed < $limit) {
        $job = $queue->pop();
        if (!$job) break;
        $queue->process($job);
        $processed++;
    }
    echo date('[Y-m-d H:i:s]') . " Queue: {$processed} jobs processed\n";
}

function cmd_cleanup(): void {
    $db = Database::getInstance();
    $db->query("SELECT cleanup_activity_logs()");
    $db->query("SELECT cleanup_health_logs()");
    $db->query("SELECT cleanup_job_queue()");
    $db->query("DELETE FROM api_tokens WHERE expires_at < NOW()");
    RateLimiter::cleanup();
    echo date('[Y-m-d H:i:s]') . " Cleanup done\n";
}

function cmd_health(): void {
    $db  = Database::getInstance();
    $row = $db->fetchOne("SELECT 1 AS ok");
    $ok  = !empty($row);
    echo date('[Y-m-d H:i:s]') . ' Health: ' . ($ok ? 'ok' : 'db_down') . "\n";
    exit($ok ? 0 : 1);
}

function cmd_help(): void {
    echo "Usage: php cli/worker.php <command>\n";
    echo "  refresh-mv      Refresh materialized views\n";
    echo "  process-queue   Process job queue\n";
    echo "  cleanup         Clean expired data\n";
    echo "  health          Health check\n";
}
