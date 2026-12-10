<?php
// =====================================================
// views/pages/health_dashboard.php — Health Dashboard
// يُشغَّل من: GET /admin/health
// يتطلب: Admin أو Owner
// =====================================================
if (!defined('RUYA_ROOT')) {
    define('RUYA_ROOT', dirname(__DIR__, 2));
    require_once RUYA_ROOT . '/bootstrap.php';
}

\Ruya\Core\Middleware::forAdmin();

$db    = \Ruya\Core\Database::getInstance();
$start = hrtime(true);

// ── جمع البيانات ──────────────────────────────────
$metrics = [];

$cache = \Ruya\Cache\CacheManager::getInstance();

// DB — Cached Metrics (TTL 60s = يتوافق مع meta refresh)
try {
    $dbRow = $cache->remember('health:db_metrics', 60, function () use ($db) {
        return $db->fetchOne("
            SELECT
              (SELECT COUNT(*) FROM users
               WHERE is_active=TRUE AND deleted_at IS NULL)            AS users,
              (SELECT COUNT(*) FROM institutions WHERE is_active=TRUE) AS institutions,
              (SELECT COUNT(*) FROM courses
               WHERE is_published=TRUE AND deleted_at IS NULL)         AS courses,
              (SELECT COUNT(*) FROM job_queue WHERE status='pending')  AS queue_pending,
              (SELECT COUNT(*) FROM job_queue WHERE status='failed')   AS queue_failed,
              (SELECT COUNT(*) FROM audit_logs
               WHERE severity='critical'
                 AND created_at > NOW() - INTERVAL '24h')             AS critical_events_24h,
              (SELECT COUNT(*) FROM audit_logs
               WHERE action LIKE 'login.failed%'
                 AND created_at > NOW() - INTERVAL '1h')              AS login_fails_1h,
              (SELECT ROUND(100.0 * blks_hit / NULLIF(blks_hit+blks_read,0), 1)
               FROM pg_stat_database
               WHERE datname = current_database())                     AS db_cache_hit,
              (SELECT COUNT(*) FROM pg_stat_activity
               WHERE state = 'active')                                 AS db_connections
        ") ?? [];
    });
    $metrics['db'] = ['status' => 'ok', 'data' => $dbRow];
} catch (\Throwable $e) {
    $metrics['db'] = ['status' => 'error', 'error' => $e->getMessage()];
}

// Redis — Cached Metrics (TTL 15s) بلا اتصال مكرر
try {
    if (!$cache->ping()) throw new \RuntimeException('Redis ping failed');

    $redisMetrics = $cache->remember('health:redis_metrics', 15, function () {
        $r = new \Redis();
        $r->connect(
            $_ENV['REDIS_HOST'] ?? getenv('REDIS_HOST') ?: '127.0.0.1',
            (int)($_ENV['REDIS_PORT'] ?? 6379), 2
        );
        if ($p = ($_ENV['REDIS_PASSWORD'] ?? getenv('REDIS_PASSWORD') ?: '')) $r->auth($p);
        $info = $r->info('memory');
        return [
            'used_memory' => round(($info['used_memory'] ?? 0) / 1024 / 1024, 1),
            'queue_depth' => $r->lLen('queue:high') + $r->lLen('queue:default') + $r->lLen('queue:low'),
        ];
    });

    $metrics['redis'] = ['status' => 'ok', ...$redisMetrics];
} catch (\Throwable) {
    $metrics['redis'] = ['status' => 'error'];
}

// Backups
try {
    $lastBackup = $db->fetchOne(
        "SELECT filename, completed_at, status FROM backup_logs
         WHERE backup_type='database' AND status IN ('success','verified')
         ORDER BY completed_at DESC LIMIT 1"
    );
    $backupAge = $lastBackup
        ? (int)((time() - strtotime($lastBackup['completed_at'])) / 3600)
        : null;
    $metrics['backup'] = [
        'status'         => $backupAge !== null && $backupAge < 25 ? 'ok' : 'warn',
        'last_backup'    => $lastBackup['filename'] ?? 'لا يوجد',
        'age_hours'      => $backupAge,
        'completed_at'   => $lastBackup['completed_at'] ?? null,
    ];
} catch (\Throwable) {
    $metrics['backup'] = ['status' => 'error'];
}

// Disk
$uploadsDir = defined('UPLOAD_DIR') ? UPLOAD_DIR : '/tmp';
$freeBytes  = @disk_free_space($uploadsDir);
$totalBytes = @disk_total_space($uploadsDir);
$usedPct    = $totalBytes ? round((1 - $freeBytes / $totalBytes) * 100) : 0;
$metrics['disk'] = [
    'status'      => $usedPct < 85 ? 'ok' : ($usedPct < 95 ? 'warn' : 'error'),
    'used_pct'    => $usedPct,
    'free_gb'     => $freeBytes ? round($freeBytes / 1073741824, 1) : null,
];

// PHP
$metrics['php'] = [
    'status'      => 'ok',
    'version'     => PHP_VERSION,
    'memory_mb'   => round(memory_get_usage(true) / 1048576, 1),
    'opcache'     => function_exists('opcache_get_status') && opcache_get_status() !== false,
];

$loadMs = (int)((hrtime(true) - $start) / 1e6);

// ── Render ────────────────────────────────────────
$overall = 'ok';
foreach ($metrics as $m) {
    if (($m['status'] ?? '') === 'error') { $overall = 'error'; break; }
    if (($m['status'] ?? '') === 'warn')    $overall = 'warn';
}

$statusColor = ['ok' => '#3DD68C', 'warn' => '#F5C842', 'error' => '#F25F5F'];
$statusLabel = ['ok' => 'تعمل بشكل طبيعي', 'warn' => 'تحذيرات', 'error' => 'مشاكل حرجة'];
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<meta http-equiv="refresh" content="60">
<title>لوحة مراقبة النظام — رؤية</title>
<style>
  *{box-sizing:border-box;margin:0;padding:0}
  body{font-family:'Segoe UI',Tahoma,sans-serif;background:#0D0F14;color:#E2E8F4;min-height:100vh;direction:rtl}
  .header{background:#141720;border-bottom:1px solid #252A3A;padding:18px 28px;
          display:flex;align-items:center;justify-content:space-between}
  .header h1{font-size:18px;font-weight:700}
  .overall{display:flex;align-items:center;gap:10px;font-size:14px}
  .dot{width:12px;height:12px;border-radius:50%}
  .grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:16px;padding:24px}
  .card{background:#141720;border:1px solid #252A3A;border-radius:10px;padding:20px}
  .card-title{font-size:12px;font-weight:700;color:#7A85A0;text-transform:uppercase;
              letter-spacing:.08em;margin-bottom:14px;display:flex;align-items:center;gap:8px}
  .metric{display:flex;justify-content:space-between;align-items:center;
          padding:8px 0;border-bottom:1px solid #1C2030}
  .metric:last-child{border-bottom:none}
  .metric-label{font-size:13px;color:#7A85A0}
  .metric-value{font-size:13px;font-weight:600;font-family:monospace}
  .badge{padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700}
  .ok   {background:rgba(61,214,140,.15);color:#3DD68C}
  .warn {background:rgba(245,200,66,.15);color:#F5C842}
  .error{background:rgba(242,95,95,.15);color:#F25F5F}
  .footer{text-align:center;color:#475569;font-size:12px;padding:16px;
          font-family:monospace}
</style>
</head>
<body>
<div class="header">
  <h1>🖥 لوحة مراقبة النظام — رؤية</h1>
  <div class="overall">
    <div class="dot" style="background:<?= $statusColor[$overall] ?>"></div>
    <span><?= $statusLabel[$overall] ?></span>
    <span style="color:#475569">| تحديث تلقائي كل 60 ثانية</span>
  </div>
</div>

<div class="grid">

  <!-- Database -->
  <div class="card">
    <div class="card-title">
      🗄 قاعدة البيانات
      <span class="badge <?= $metrics['db']['status'] ?>"><?= $metrics['db']['status'] === 'ok' ? 'متاحة' : 'خطأ' ?></span>
    </div>
    <?php if ($metrics['db']['status'] === 'ok' && isset($metrics['db']['data'])): $d = $metrics['db']['data']; ?>
    <div class="metric"><span class="metric-label">المستخدمون النشطون</span><span class="metric-value"><?= number_format($d['users']) ?></span></div>
    <div class="metric"><span class="metric-label">المؤسسات</span><span class="metric-value"><?= number_format($d['institutions']) ?></span></div>
    <div class="metric"><span class="metric-label">الكورسات المنشورة</span><span class="metric-value"><?= number_format($d['courses']) ?></span></div>
    <div class="metric"><span class="metric-label">Cache Hit Rate</span><span class="metric-value" style="color:<?= $d['db_cache_hit'] > 95 ? '#3DD68C' : '#F5C842' ?>"><?= $d['db_cache_hit'] ?>%</span></div>
    <div class="metric"><span class="metric-label">الاتصالات النشطة</span><span class="metric-value"><?= $d['db_connections'] ?></span></div>
    <?php else: ?>
    <div class="metric"><span class="metric-value" style="color:#F25F5F">تعذّر الاتصال بقاعدة البيانات</span></div>
    <?php endif; ?>
  </div>

  <!-- Queue -->
  <div class="card">
    <?php $qFailed = (int)($metrics['db']['data']['queue_failed'] ?? 0); ?>
    <div class="card-title">
      ⚙️ قائمة المهام
      <span class="badge <?= $qFailed > 0 ? 'warn' : 'ok' ?>"><?= $qFailed > 0 ? "{$qFailed} فاشلة" : 'طبيعية' ?></span>
    </div>
    <div class="metric"><span class="metric-label">في الانتظار (DB)</span><span class="metric-value"><?= number_format($metrics['db']['data']['queue_pending'] ?? 0) ?></span></div>
    <div class="metric"><span class="metric-label">في الانتظار (Redis)</span><span class="metric-value"><?= $metrics['redis']['queue_depth'] ?? '—' ?></span></div>
    <div class="metric"><span class="metric-label">فاشلة</span><span class="metric-value" style="color:<?= $qFailed > 0 ? '#F5C842' : '#3DD68C' ?>"><?= $qFailed ?></span></div>
  </div>

  <!-- Security -->
  <div class="card">
    <?php $critEvents = (int)($metrics['db']['data']['critical_events_24h'] ?? 0);
          $loginFails = (int)($metrics['db']['data']['login_fails_1h']      ?? 0); ?>
    <div class="card-title">
      🔐 الأمان
      <span class="badge <?= ($critEvents > 0 || $loginFails > 10) ? 'warn' : 'ok' ?>"><?= ($critEvents > 0 || $loginFails > 10) ? 'تحقق' : 'طبيعي' ?></span>
    </div>
    <div class="metric"><span class="metric-label">أحداث حرجة (24س)</span><span class="metric-value" style="color:<?= $critEvents > 0 ? '#F5C842' : '#3DD68C' ?>"><?= $critEvents ?></span></div>
    <div class="metric"><span class="metric-label">فشل تسجيل الدخول (1س)</span><span class="metric-value" style="color:<?= $loginFails > 10 ? '#F5C842' : '#3DD68C' ?>"><?= $loginFails ?></span></div>
  </div>

  <!-- Redis -->
  <div class="card">
    <div class="card-title">
      ⚡ Redis
      <span class="badge <?= $metrics['redis']['status'] ?>"><?= $metrics['redis']['status'] === 'ok' ? 'متاح' : 'غير متاح' ?></span>
    </div>
    <?php if ($metrics['redis']['status'] === 'ok'): ?>
    <div class="metric"><span class="metric-label">الذاكرة المستخدمة</span><span class="metric-value"><?= $metrics['redis']['used_memory'] ?> MB</span></div>
    <?php else: ?>
    <div class="metric"><span class="metric-value" style="color:#F25F5F">Redis غير متاح</span></div>
    <?php endif; ?>
  </div>

  <!-- Backup -->
  <div class="card">
    <div class="card-title">
      💾 النسخ الاحتياطية
      <span class="badge <?= $metrics['backup']['status'] ?>"><?= $metrics['backup']['status'] === 'ok' ? 'حديثة' : ($metrics['backup']['status'] === 'warn' ? 'قديمة' : 'لا يوجد') ?></span>
    </div>
    <div class="metric"><span class="metric-label">آخر نسخة</span><span class="metric-value" style="font-size:11px"><?= htmlspecialchars(substr($metrics['backup']['last_backup'], 0, 30)) ?></span></div>
    <div class="metric"><span class="metric-label">عمر النسخة</span>
      <span class="metric-value" style="color:<?= ($metrics['backup']['age_hours'] ?? 99) < 25 ? '#3DD68C' : '#F5C842' ?>">
        <?= $metrics['backup']['age_hours'] !== null ? $metrics['backup']['age_hours'] . ' ساعة' : '—' ?>
      </span>
    </div>
  </div>

  <!-- Disk -->
  <div class="card">
    <div class="card-title">
      📁 التخزين
      <span class="badge <?= $metrics['disk']['status'] ?>"><?= $metrics['disk']['used_pct'] ?>% مستخدم</span>
    </div>
    <div class="metric"><span class="metric-label">المساحة الحرة</span><span class="metric-value"><?= $metrics['disk']['free_gb'] ?? '—' ?> GB</span></div>
    <div style="background:#1C2030;border-radius:4px;height:6px;margin-top:12px">
      <div style="background:<?= $statusColor[$metrics['disk']['status']] ?>;width:<?= $metrics['disk']['used_pct'] ?>%;height:100%;border-radius:4px;transition:width .3s"></div>
    </div>
  </div>

  <!-- PHP -->
  <div class="card">
    <div class="card-title">🐘 PHP</div>
    <div class="metric"><span class="metric-label">الإصدار</span><span class="metric-value"><?= PHP_VERSION ?></span></div>
    <div class="metric"><span class="metric-label">الذاكرة</span><span class="metric-value"><?= $metrics['php']['memory_mb'] ?> MB</span></div>
    <div class="metric"><span class="metric-label">OPcache</span>
      <span class="badge <?= $metrics['php']['opcache'] ? 'ok' : 'warn' ?>"><?= $metrics['php']['opcache'] ? 'مفعَّل' : 'معطَّل' ?></span>
    </div>
  </div>

</div>

<div class="footer">
  تحميل الصفحة: <?= $loadMs ?>ms &nbsp;|&nbsp; <?= date('Y-m-d H:i:s') ?> &nbsp;|&nbsp;
  <a href="/api/v1/health" style="color:#4F8EF7">Health API JSON</a> &nbsp;|&nbsp;
  <a href="/api/v1/metrics" style="color:#4F8EF7">Prometheus Metrics</a>
</div>
</body>
</html>
