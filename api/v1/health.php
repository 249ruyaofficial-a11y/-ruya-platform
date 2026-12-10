<?php
// =====================================================
// api/v1/health.php — System Health Check Endpoint
// GET /api/v1/health
//
// الحماية (SECURITY FIX SEC-007):
//   - الـ Docker health check (127.0.0.1) يمر مباشرة
//   - أي IP خارجي يحتاج Bearer token (METRICS_TOKEN)
//     أو أن يكون ضمن METRICS_ALLOWED_IPS
// =====================================================

require_once __DIR__ . '/../../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header_remove('X-Powered-By');

// ── Access Control ────────────────────────────────────
// Docker health check يستخدم 127.0.0.1 — يمر بدون token
$clientIp   = $_SERVER['REMOTE_ADDR'] ?? '';
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$healthToken = $_ENV['METRICS_TOKEN'] ?? getenv('METRICS_TOKEN') ?: '';

$isInternal = in_array($clientIp, ['127.0.0.1', '::1'], true);
$hasToken   = $healthToken && hash_equals('Bearer ' . $healthToken, $authHeader);

// قراءة CIDRs مسموحة من .env
$extraCidrs = $_ENV['METRICS_ALLOWED_IPS'] ?? getenv('METRICS_ALLOWED_IPS') ?: '';
if (!$isInternal && $extraCidrs) {
    foreach (array_map('trim', explode(',', $extraCidrs)) as $cidr) {
        if (!$cidr) continue;
        // IPv4 CIDR match
        if (str_contains($cidr, '/')) {
            [$subnet, $bits] = explode('/', $cidr, 2);
            $bits = (int)$bits;
            $il = ip2long($clientIp); $sl = ip2long($subnet);
            if ($il !== false && $sl !== false) {
                $mask = $bits > 0 ? (~0 << (32 - $bits)) : 0;
                if (($il & $mask) === ($sl & $mask)) { $isInternal = true; break; }
            }
        } elseif ($clientIp === $cidr) {
            $isInternal = true; break;
        }
    }
}

if (!$isInternal && !$hasToken) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Forbidden']);
    exit;
}
// ── /Access Control ───────────────────────────────────

$start = hrtime(true);

$status = [
    'status'    => 'ok',
    'version'   => defined('APP_VERSION') ? APP_VERSION : 'unknown',
    'timestamp' => date('c'),
    'services'  => [],
];

// ---- Database ----
try {
    $dbStart = hrtime(true);
    $db  = Database::getInstance();
    $row = $db->fetchOne("SELECT 1 AS ping");
    $dbMs = (int)((hrtime(true) - $dbStart) / 1e6);
    $status['services']['database'] = ['status' => 'ok', 'latency_ms' => $dbMs];
} catch (\Throwable $e) {
    $status['services']['database'] = ['status' => 'down', 'error' => 'connection failed'];
    $status['status'] = 'degraded';
}

// ---- Redis ----
$redisOk = false;
if (extension_loaded('redis')) {
    try {
        $r = new \Redis();
        $host = $_ENV['REDIS_HOST'] ?? getenv('REDIS_HOST') ?: '127.0.0.1';
        $port = (int)($_ENV['REDIS_PORT'] ?? getenv('REDIS_PORT') ?: 6379);
        $pass = $_ENV['REDIS_PASSWORD'] ?? getenv('REDIS_PASSWORD') ?: '';
        $rStart = hrtime(true);
        if ($r->connect($host, $port, 1.0) && (!$pass || $r->auth($pass)) && $r->ping()) {
            $rMs = (int)((hrtime(true) - $rStart) / 1e6);
            $status['services']['redis'] = ['status' => 'ok', 'latency_ms' => $rMs];
            $redisOk = true;
        }
    } catch (\Throwable) {}
}
if (!$redisOk) {
    $status['services']['redis'] = ['status' => 'unavailable'];
    // Redis is optional — don't degrade status
}

// ---- Storage ----
$storageOk = is_writable(RUYA_ROOT . '/storage/uploads')
          && is_writable(RUYA_ROOT . '/storage/logs');
$status['services']['storage'] = ['status' => $storageOk ? 'ok' : 'degraded'];
if (!$storageOk) $status['status'] = 'degraded';

// ---- Cache driver ----
if (class_exists('Ruya\\Cache\\CacheManager')) {
    $cache = \Ruya\Cache\CacheManager::getInstance();
    $status['services']['cache'] = ['driver' => $cache->getDriver()];
}

// ---- Overall latency ----
$status['latency_ms'] = (int)((hrtime(true) - $start) / 1e6);

$httpCode = $status['status'] === 'ok' ? 200 : 503;
http_response_code($httpCode);
echo json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
