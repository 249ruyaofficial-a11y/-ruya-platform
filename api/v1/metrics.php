<?php
// =====================================================
// GET /api/v1/metrics — Prometheus Metrics Endpoint
// يُستخدم مع Prometheus scraper لجمع الـ metrics.
//
// الحماية: Bearer token أو IP whitelist
// =====================================================
require_once __DIR__ . '/api_bootstrap.php';

// Authorization: Bearer token أو IP whitelist
$metricsToken = $_ENV['METRICS_TOKEN'] ?? getenv('METRICS_TOKEN') ?: '';
$authHeader   = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$clientIp     = $_SERVER['REMOTE_ADDR'] ?? '';

// SECURITY FIX (SEC-004): CIDR matching حقيقي بدلاً من str_starts_with
// str_starts_with('172.') كان يسمح لأي IP يبدأ بـ 172 بما في ذلك 172.31.x.x (AWS Public)
function ipInCidr(string $ip, string $cidr): bool {
    if (!str_contains($cidr, '/')) {
        return $ip === $cidr;
    }
    [$subnet, $bits] = explode('/', $cidr, 2);
    $bits = (int)$bits;
    // IPv4 فقط
    $ipLong     = ip2long($ip);
    $subnetLong = ip2long($subnet);
    if ($ipLong === false || $subnetLong === false) return false;
    $mask = $bits > 0 ? (~0 << (32 - $bits)) : 0;
    return ($ipLong & $mask) === ($subnetLong & $mask);
}

// Docker internal networks فقط: 172.16.0.0/12 هو النطاق الصحيح
// (يشمل 172.16.x.x – 172.31.x.x داخل Docker فقط عند عزل الـ network)
$allowedCidrs = [
    '127.0.0.1',       // localhost IPv4
    '::1',             // localhost IPv6
    '172.16.0.0/12',   // Docker bridge networks (المُعرَّفة في docker-compose network)
    '10.0.0.0/8',      // Docker overlay networks
];

// قراءة CIDRs إضافية من .env (مثال: METRICS_ALLOWED_IPS=192.168.1.0/24,10.10.0.0/16)
$extraCidrs = $_ENV['METRICS_ALLOWED_IPS'] ?? getenv('METRICS_ALLOWED_IPS') ?: '';
if ($extraCidrs) {
    foreach (array_map('trim', explode(',', $extraCidrs)) as $cidr) {
        if ($cidr) $allowedCidrs[] = $cidr;
    }
}

$isAllowedIp = false;
foreach ($allowedCidrs as $cidr) {
    if (ipInCidr($clientIp, $cidr)) {
        $isAllowedIp = true;
        break;
    }
}

$hasToken = $metricsToken && hash_equals('Bearer ' . $metricsToken, $authHeader);

if (!$isAllowedIp && !$hasToken) {
    http_response_code(403);
    exit("Forbidden\n");
}

$db    = Database::getInstance();
$start = hrtime(true);

// ─── جمع البيانات ──────────────────────────────────
$stats = [];
try {
    $row = $db->fetchOne("
        SELECT
          (SELECT COUNT(*) FROM users   WHERE is_active=TRUE AND deleted_at IS NULL) AS active_users,
          (SELECT COUNT(*) FROM courses WHERE is_published=TRUE AND deleted_at IS NULL) AS active_courses,
          (SELECT COUNT(*) FROM enrollments WHERE enrolled_at > NOW() - INTERVAL '24 hours') AS enroll_24h,
          (SELECT COUNT(*) FROM activity_log WHERE created_at > NOW() - INTERVAL '1 hour') AS activity_1h,
          (SELECT COUNT(*) FROM notifications WHERE is_read=FALSE) AS unread_notifs,
          (SELECT COUNT(*) FROM job_queue WHERE status='pending') AS queue_pending,
          (SELECT COUNT(*) FROM job_queue WHERE status='failed') AS queue_failed,
          (SELECT COUNT(*) FROM pg_stat_activity WHERE state='active') AS db_connections,
          (SELECT ROUND(100.0 * blks_hit / NULLIF(blks_hit+blks_read,0),2)
           FROM pg_stat_database WHERE datname=current_database()) AS db_cache_hit
    ") ?? [];
    $stats = $row;
} catch (\Throwable) {}

// Redis stats
$redisQueueDepth = 0;
try {
    $redis = new Redis();
    $redis->connect(
        $_ENV['REDIS_HOST'] ?? getenv('REDIS_HOST') ?: '127.0.0.1',
        (int)($_ENV['REDIS_PORT'] ?? getenv('REDIS_PORT') ?: 6379)
    );
    if ($pass = ($_ENV['REDIS_PASSWORD'] ?? getenv('REDIS_PASSWORD') ?: '')) {
        $redis->auth($pass);
    }
    $redisQueueDepth = (int)($redis->lLen('queue:high') + $redis->lLen('queue:default') + $redis->lLen('queue:low'));
    $redisConnected  = 1;
} catch (\Throwable) {
    $redisConnected = 0;
}

$scrapeMs  = (int)((hrtime(true) - $start) / 1e6);
$memUsage  = round(memory_get_usage(true) / 1024 / 1024, 2);
$opcEnabled= (extension_loaded('Zend OPcache') && opcache_get_status() !== false) ? 1 : 0;

// ─── Prometheus Format ──────────────────────────────

// ─── Backup metrics ──────────────────────────────────
try {
    $bkp = $db->fetchOne("
        SELECT
          COUNT(*) FILTER (WHERE status = 'success' AND started_at > NOW() - INTERVAL '24h') AS success_24h,
          COUNT(*) FILTER (WHERE status = 'failed'  AND started_at > NOW() - INTERVAL '24h') AS failed_24h,
          EXTRACT(EPOCH FROM (NOW() - MAX(completed_at) FILTER (WHERE backup_type='database' AND status='success')))::INT AS db_backup_age_sec
        FROM backup_logs
    ") ?? [];
} catch (\Throwable) { $bkp = []; }

// ─── Audit metrics ────────────────────────────────────
try {
    $audit = $db->fetchOne("
        SELECT
          COUNT(*) FILTER (WHERE severity='critical' AND created_at > NOW() - INTERVAL '1h') AS critical_1h,
          COUNT(*) FILTER (WHERE action LIKE 'login.failed%' AND created_at > NOW() - INTERVAL '1h') AS login_fail_1h,
          COUNT(*) FILTER (WHERE created_at > NOW() - INTERVAL '1h') AS total_1h
        FROM audit_logs
    ") ?? [];
} catch (\Throwable) { $audit = []; }

header('Content-Type: text/plain; version=0.0.4; charset=utf-8');

$out = [];
$ts  = time() . '000'; // Prometheus timestamp in ms

$g = function(string $name, string $help, $value, string $type = 'gauge') use (&$out, $ts) {
    $out[] = "# HELP ruya_{$name} {$help}";
    $out[] = "# TYPE ruya_{$name} {$type}";
    $out[] = "ruya_{$name} {$value} {$ts}";
    $out[] = "";
};

$g('active_users',       'Total active users on platform',        $stats['active_users']  ?? 0);
$g('active_courses',     'Total published courses',               $stats['active_courses'] ?? 0);
$g('enrollments_24h',    'New enrollments in last 24 hours',      $stats['enroll_24h']    ?? 0, 'counter');
$g('activity_1h',        'Activity log entries in last 1 hour',   $stats['activity_1h']   ?? 0, 'counter');
$g('unread_notifications','Total unread notifications',           $stats['unread_notifs'] ?? 0);
$g('queue_pending',      'Jobs pending in DB queue',              $stats['queue_pending'] ?? 0);
$g('queue_failed',       'Failed jobs in DB queue',               $stats['queue_failed']  ?? 0);
$g('redis_queue_depth',  'Total jobs in Redis queues',            $redisQueueDepth);
$g('redis_connected',    'Redis connectivity (1=ok, 0=down)',     $redisConnected);
$g('db_connections',     'Active PostgreSQL connections',         $stats['db_connections'] ?? 0);
$g('db_cache_hit_ratio', 'PostgreSQL buffer cache hit ratio (%)', $stats['db_cache_hit']  ?? 0);
$g('php_memory_mb',      'PHP memory usage in MB',                $memUsage);
$g('opcache_enabled',    'OPcache status (1=on, 0=off)',          $opcEnabled);
$g('scrape_duration_ms', 'Time to generate this metrics page',   $scrapeMs);

$g('backup_success_24h',   'Successful backups in last 24h',          $bkp['success_24h']       ?? 0, 'counter');
$g('backup_failed_24h',    'Failed backups in last 24h',              $bkp['failed_24h']        ?? 0, 'counter');
$g('backup_db_age_sec',    'Seconds since last successful DB backup',  $bkp['db_backup_age_sec'] ?? 0);
$g('audit_critical_1h',   'Critical audit events in last 1h',         $audit['critical_1h']     ?? 0, 'counter');
$g('audit_login_fail_1h', 'Failed login attempts in last 1h',         $audit['login_fail_1h']   ?? 0, 'counter');
$g('audit_events_1h',     'Total audit events in last 1h',            $audit['total_1h']        ?? 0, 'counter');

echo implode("\n", $out);
