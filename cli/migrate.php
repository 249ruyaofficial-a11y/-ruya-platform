<?php
// =====================================================
// cli/migrate.php — Ruya Migration Runner
//
// الاستخدام:
//   php cli/migrate.php            → run all pending
//   php cli/migrate.php --status   → show migration status
//   php cli/migrate.php --dry-run  → عرض ما سيُشغَّل بدون تنفيذ
//   php cli/migrate.php --rollback → [محدود] عرض آخر migration
// =====================================================
if (php_sapi_name() !== 'cli') {
    exit("يُشغَّل من CLI فقط.\n");
}

define('RUYA_ROOT', dirname(__DIR__));
require_once RUYA_ROOT . '/bootstrap.php';

// ─── Colors ──────────────────────────────────────────
function clr(string $text, string $color): string {
    $c = ['green'=>'32','red'=>'31','yellow'=>'33','cyan'=>'36','bold'=>'1','reset'=>'0'];
    return "\033[{$c[$color]}m{$text}\033[0m";
}
function ok(string $msg):  void { echo clr('  ✓ ', 'green')  . $msg . "\n"; }
function err(string $msg): void { echo clr('  ✗ ', 'red')    . $msg . "\n"; }
function inf(string $msg): void { echo clr('  → ', 'cyan')   . $msg . "\n"; }
function warn(string $msg):void { echo clr('  ⚠ ', 'yellow') . $msg . "\n"; }

// ─── Args ─────────────────────────────────────────────
$args    = array_slice($argv, 1);
$dryRun  = in_array('--dry-run', $args);
$status  = in_array('--status', $args);

// ─── DB connection ────────────────────────────────────
try {
    $db  = Database::getInstance();
    $pdo = $db->getConnection();
} catch (\Throwable $e) {
    err("فشل الاتصال بقاعدة البيانات: " . $e->getMessage());
    exit(1);
}

// ─── Ensure tracking table ────────────────────────────
$pdo->exec("
    CREATE TABLE IF NOT EXISTS schema_migrations (
        version     VARCHAR(200) PRIMARY KEY,
        applied_at  TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
        checksum    VARCHAR(64)  NOT NULL,
        duration_ms INT
    );
");

// ─── Load applied migrations ──────────────────────────
$applied = [];
foreach ($pdo->query("SELECT version, applied_at, checksum FROM schema_migrations ORDER BY applied_at") as $row) {
    $applied[$row['version']] = $row;
}

// ─── Discover migration files ─────────────────────────
$files = glob(RUYA_ROOT . '/migrations/*.sql');
if (!$files) { warn("لا توجد ملفات migration في /migrations/"); exit(0); }

usort($files, fn($a, $b) => basename($a) <=> basename($b)); // ترتيب أبجدي = ترتيب زمني

// Files with this header are preserved for review and never auto-applied.
function isManualReviewMigration(string $file): bool {
    $header = file_get_contents($file, false, null, 0, 2048);
    return is_string($header)
        && preg_match('/^\\s*--\\s*RUYA-MIGRATION:\\s*MANUAL-REVIEW\\s*$/mi', $header) === 1;
}

// ─── STATUS mode ─────────────────────────────────────
if ($status) {
    echo "\n" . clr('=== Migration Status ===', 'bold') . "\n\n";
    $pending = 0;
    foreach ($files as $file) {
        $name     = basename($file);
        $checksum = hash_file('sha256', $file);
        if (isset($applied[$name])) {
            $row = $applied[$name];
            $mark = $row['checksum'] === $checksum
                ? clr('  ✓ applied  ', 'green')
                : clr('  ⚠ MODIFIED ', 'yellow'); // الملف تغيّر بعد التطبيق
            echo $mark . "  $name   [{$row['applied_at']}]\n";
        } elseif (isManualReviewMigration($file)) {
            echo clr('  ◇ manual review ', 'yellow') . "  $name\n";
        } else {
            echo clr('  ○ pending  ', 'cyan') . "  $name\n";
            $pending++;
        }
    }
    echo "\n" . ($pending ? clr("  $pending migration(s) pending", 'yellow') : clr("  All migrations applied ✓", 'green')) . "\n\n";
    exit(0);
}

// ─── RUN pending migrations ───────────────────────────
$manualReview = array_filter($files, fn($f) => isManualReviewMigration($f));
$pending = array_filter(
    $files,
    fn($f) => !isset($applied[basename($f)]) && !isManualReviewMigration($f)
);

if (!$pending) {
    ok("لا توجد migrations معتمدة معلّقة.");
    if ($manualReview) {
        warn(count($manualReview) . " ملف/ملفات محفوظة للمراجعة اليدوية ولم يتم تنفيذها.");
    }
    exit(0);
}

echo "\n" . clr('=== Ruya Migration Runner ===', 'bold') . "\n";
if ($dryRun) { warn("DRY RUN — لن يُنفَّذ شيء فعلياً\n"); }

$failed = 0;
foreach ($pending as $file) {
    $name     = basename($file);
    $sql      = file_get_contents($file);
    $checksum = hash('sha256', $sql);

    inf("تشغيل: $name");

    if ($dryRun) { ok("(dry-run) تم تخطّيه"); continue; }

    // تشغيل في transaction
    $t0 = microtime(true);
    try {
        $pdo->beginTransaction();
        $pdo->exec($sql);

        // تسجيل في tracking table
        $stmt = $pdo->prepare(
            "INSERT INTO schema_migrations (version, checksum, duration_ms)
             VALUES (?, ?, ?)
             ON CONFLICT (version) DO NOTHING"
        );
        $stmt->execute([$name, $checksum, (int)((microtime(true) - $t0) * 1000)]);

        $pdo->commit();
        $ms = (int)((microtime(true) - $t0) * 1000);
        ok("$name ({$ms}ms)");

    } catch (\Throwable $e) {
        $pdo->rollBack();
        err("فشل: $name");
        err("   " . $e->getMessage());
        $failed++;
        // وقف عند أول فشل — لا نكمل على قاعدة بيانات غير متسقة
        echo "\n";
        err("تم الإيقاف بسبب فشل migration. راجع الخطأ وأعد المحاولة.");
        exit(1);
    }
}

if ($manualReview) {
    warn(count($manualReview) . " ملف/ملفات مستثناة صراحةً للمراجعة اليدوية.");
}

echo "\n";
if ($failed === 0) {
    ok("اكتملت كل migrations بنجاح.");
} else {
    err("فشلت $failed migration(s).");
    exit(1);
}
