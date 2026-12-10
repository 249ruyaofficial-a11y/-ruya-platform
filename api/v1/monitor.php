<?php
// =====================================================
// api/v1/monitor.php — System Monitoring Dashboard
// GET /api/v1/monitor — admin/owner only
// Provides: DB stats, queue stats, cache, errors, performance
// =====================================================
require_once __DIR__ . '/api_bootstrap.php';

$user = api_auth();
\Ruya\Http\ApiMiddleware::requireRole(ROLE_ADMIN, ROLE_OWNER);

$db    = Database::getInstance();
$start = hrtime(true);

// ── Database Stats ─────────────────────────────────
try {
    $dbPing   = hrtime(true);
    $db->fetchOne("SELECT 1");
    $dbMs     = (int)((hrtime(true) - $dbPing) / 1e6);
    $dbStatus = 'ok';
} catch (\Throwable) {
    $dbMs = -1; $dbStatus = 'down';
}

$dbStats = [];
try {
    $dbStats = $db->fetchOne("
        SELECT
          (SELECT COUNT(*) FROM users   WHERE is_active=TRUE AND deleted_at IS NULL) AS active_users,
          (SELECT COUNT(*) FROM courses WHERE is_published=TRUE AND deleted_at IS NULL) AS active_courses,
          (SELECT COUNT(*) FROM enrollments WHERE enrolled_at > NOW() - INTERVAL '24 hours') AS enroll_24h,
          (SELECT COUNT(*) FROM activity_log WHERE created_at > NOW() - INTERVAL '1 hour') AS activity_1h,
          (SELECT COUNT(*) FROM notifications WHERE is_read=FALSE) AS unread_notifs,
          (SELECT COUNT(*) FROM payment_receipts WHERE status='pending') AS pending_receipts,
          (SELECT COUNT(*) FROM student_requests  WHERE status='pending') AS pending_requests
    ") ?? [];
} catch (\Throwable) {}

// ── PostgreSQL System ──────────────────────────────
$pgInfo = [];
try {
    $pgInfo = $db->fetchOne("
        SELECT
          pg_size_pretty(pg_database_size(current_database())) AS db_size,
          (SELECT COUNT(*) FROM pg_stat_activity WHERE state='active') AS active_connections,
          (SELECT COUNT(*) FROM pg_stat_activity WHERE wait_event_type='Lock') AS lock_waits,
          (SELECT ROUND(100.0 * blks_hit / NULLIF(blks_hit + blks_read, 0), 2)
           FROM pg_stat_database WHERE datname=current_database()) AS cache_hit_ratio
    ") ?? [];
} catch (\Throwable) {}

// ── Slow Queries (last 5 from pg_stat_statements) ──
$slowQueries = [];
try {
    $slowQueries = $db->fetchAll("
        SELECT
          LEFT(query, 100) AS query_preview,
          ROUND(mean_exec_time::numeric, 2) AS mean_ms,
          calls,
          ROUND(total_exec_time::numeric, 2) AS total_ms
        FROM pg_stat_statements
        WHERE mean_exec_time > 100
        ORDER BY mean_exec_time DESC
        LIMIT 5
    ");
} catch (\Throwable) {}

// ── Queue Stats ────────────────────────────────────
$queueStats = \Ruya\Queue\JobQueue::stats();

try {
    $queueDetail = $db->fetchAll("SELECT * FROM v_queue_stats") ?? [];
    $queueStats['detail'] = $queueDetail;
} catch (\Throwable) {}

// ── Cache Stats ────────────────────────────────────
$cacheStats = ['driver' => 'unknown', 'status' => 'unknown'];
if (class_exists('Ruya\\Cache\\CacheManager')) {
    $cache       = \Ruya\Cache\CacheManager::getInstance();
    $cacheStats  = [
        'driver'  => $cache->getDriver(),
        'healthy' => $cache->ping(),
    ];
}

// ── Redis Stats ────────────────────────────────────
$redisStats = ['status' => 'unavailable'];
if (extension_loaded('redis')) {
    try {
        $r    = new \Redis();
        $host = $_ENV['REDIS_HOST'] ?? getenv('REDIS_HOST') ?: '127.0.0.1';
        $port = (int)($_ENV['REDIS_PORT'] ?? getenv('REDIS_PORT') ?: 6379);
        $pass = $_ENV['REDIS_PASSWORD'] ?? getenv('REDIS_PASSWORD') ?: '';
        if ($r->connect($host, $port, 1.0) && (!$pass || $r->auth($pass))) {
            $info = $r->info();
            $redisStats = [
                'status'            => 'ok',
                'version'           => $info['redis_version'] ?? '-',
                'connected_clients' => $info['connected_clients'] ?? 0,
                'used_memory_human' => $info['used_memory_human'] ?? '-',
                'hit_rate'          => isset($info['keyspace_hits'], $info['keyspace_misses'])
                    ? round($info['keyspace_hits'] / max(1, $info['keyspace_hits'] + $info['keyspace_misses']) * 100, 1)
                    : null,
                'uptime_days'       => (int)(($info['uptime_in_seconds'] ?? 0) / 86400),
            ];
        }
    } catch (\Throwable) {}
}

// ── Log Tail (last 10 errors) ──────────────────────
$recentErrors = [];
if (defined('LOG_APP') && file_exists(LOG_APP)) {
    $lines = array_slice(
        array_filter(
            array_map('trim', @file(LOG_APP) ?: []),
            fn($l) => str_contains($l, '"level":"error"') || str_contains($l, '"level":"critical"')
        ),
        -10
    );
    foreach ($lines as $line) {
        $decoded = json_decode($line, true);
        if ($decoded) $recentErrors[] = $decoded;
    }
    $recentErrors = array_reverse(array_values($recentErrors));
}

// ── Storage ────────────────────────────────────────
$storageStats = [
    'uploads_writable' => is_writable(RUYA_ROOT . '/storage/uploads'),
    'logs_writable'    => is_writable(LOG_DIR),
    'logs_size'        => array_sum(array_map('filesize',
        glob(LOG_DIR . '*.log') ?: []
    )),
];

// ── PHP/Server Info ────────────────────────────────
$serverInfo = [
    'php_version'   => PHP_VERSION,
    'memory_limit'  => ini_get('memory_limit'),
    'memory_usage'  => round(memory_get_usage(true) / 1024 / 1024, 2) . 'MB',
    'peak_memory'   => round(memory_get_peak_usage(true) / 1024 / 1024, 2) . 'MB',
    'opcache'       => extension_loaded('Zend OPcache') && opcache_get_status() !== false,
    'apcu'          => extension_loaded('apcu') && apcu_enabled(),
    'redis_ext'     => extension_loaded('redis'),
    'pcntl'         => extension_loaded('pcntl'),
];

// ── Overall Health ─────────────────────────────────
$health = 'ok';
if ($dbStatus === 'down')             $health = 'critical';
elseif ($cacheStats['status'] ?? '' === 'unavailable') $health = 'degraded';
elseif (!$storageStats['uploads_writable']) $health = 'degraded';

$totalMs = (int)((hrtime(true) - $start) / 1e6);

ApiResponse::ok([
    'health'        => $health,
    'checked_at'    => gmdate('c'),
    'monitor_ms'    => $totalMs,
    'database'      => array_merge(['status' => $dbStatus, 'latency_ms' => $dbMs], $dbStats, $pgInfo),
    'slow_queries'  => $slowQueries,
    'queue'         => $queueStats,
    'cache'         => $cacheStats,
    'redis'         => $redisStats,
    'storage'       => $storageStats,
    'server'        => $serverInfo,
    'recent_errors' => $recentErrors,
]);

// ──────────────────────────────────────────────────────
// GET /api/v1/monitor?format=prometheus
// يُصدر metrics بصيغة Prometheus text format
// للاستخدام مع: prometheus.yml scrape_configs
// ──────────────────────────────────────────────────────
