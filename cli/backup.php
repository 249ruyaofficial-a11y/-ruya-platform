<?php
// =====================================================
// cli/backup.php — Backup CLI
//
// php cli/backup.php db          → backup database
// php cli/backup.php uploads     → backup uploads
// php cli/backup.php full        → backup both
// php cli/backup.php verify {id} → verify backup
// php cli/backup.php status      → show recent backups
// php cli/backup.php clean       → delete expired
// =====================================================
if (php_sapi_name() !== 'cli') exit("CLI only\n");

define('RUYA_ROOT', dirname(__DIR__));
require_once RUYA_ROOT . '/bootstrap.php';

// Backups are privileged system operations across all institutions.
\\Ruya\\Tenant\\TenantContext::bypass();

use Ruya\App\Services\BackupService;
use Ruya\App\Services\RestoreService;

$cmd     = $argv[1] ?? 'status';
$arg     = $argv[2] ?? null;
$service = new BackupService();

$ok  = fn(string $m)  => print("\033[32m✅ {$m}\033[0m\n");
$err = fn(string $m)  => print("\033[31m❌ {$m}\033[0m\n");
$inf = fn(string $m)  => print("\033[36m→  {$m}\033[0m\n");

switch ($cmd) {

    case 'db':
    case 'database':
        $inf("Starting database backup...");
        $result = $service->backupDatabase('cli');
        $result['success']
            ? $ok("Database backup: {$result['filename']} (" . number_format($result['size']) . " bytes)")
            : $err("Failed: {$result['error']}");
        break;

    case 'uploads':
        $inf("Starting uploads backup...");
        $result = $service->backupUploads('cli');
        $result['success']
            ? $ok("Uploads backup: {$result['filename']}")
            : $err("Failed: {$result['error']}");
        break;

    case 'full':
        $inf("Starting full backup (database + uploads)...");
        $result = $service->backupFull('cli');
        $result['database']['success'] ? $ok("Database: OK") : $err("Database: {$result['database']['error']}");
        $result['uploads']['success']  ? $ok("Uploads: OK")  : $err("Uploads: {$result['uploads']['error']}");
        break;

    case 'verify':
        if (!$arg) { $err("Usage: php cli/backup.php verify {backup_id}"); exit(1); }
        $inf("Verifying backup #{$arg}...");
        $result = $service->verifyBackup((int)$arg);
        $result['success']
            ? $ok("Backup verified. Checksum: {$result['checksum']}")
            : $err("Verification failed: {$result['error']}");
        break;

    case 'status':
        $status = $service->getStatus();
        $inf("Backup System Status");
        echo "\n";

        $db = $status['latest_database_backup'];
        echo "Latest DB backup: " . ($db ? "{$db['filename']} [{$db['status']}] {$db['completed_at']}" : "None") . "\n";

        $ul = $status['latest_uploads_backup'];
        echo "Latest uploads:   " . ($ul ? "{$ul['filename']} [{$ul['status']}] {$ul['completed_at']}" : "None") . "\n";

        echo "\nRecent backups:\n";
        foreach ($status['recent_backups'] as $b) {
            $size = $b['file_size_bytes'] ? number_format($b['file_size_bytes'] / 1024 / 1024, 1) . 'MB' : '?';
            echo "  [{$b['backup_id']}] {$b['backup_type']} | {$b['filename']} | {$b['status']} | {$size}\n";
        }
        break;

    case 'clean':
        $count = $service->cleanExpired();
        $ok("Cleaned {$count} expired backup records");
        break;

    case 'restore-db':
        if (!$arg) { $err("Usage: php cli/backup.php restore-db {backup_id}"); exit(1); }
        echo "\033[33m⚠️  DANGER: This will overwrite the current database!\033[0m\n";
        echo "Type CONFIRM to proceed: ";
        $confirm = trim(fgets(STDIN));
        if ($confirm !== 'CONFIRM') { $err("Aborted."); exit(0); }
        $restore = new RestoreService();
        $result  = $restore->restoreDatabase((int)$arg, 0, false);
        $result['success'] ? $ok("Database restored!") : $err($result['error']);
        break;

    default:
        echo "Usage: php cli/backup.php [db|uploads|full|verify {id}|status|clean|restore-db {id}]\n";
}
