<?php
// =====================================================
// app/Services/RestoreService.php
// استعادة من نسخة احتياطية مع فحوصات أمان
// =====================================================
namespace Ruya\App\Services;

use Ruya\App\Repositories\BackupRepository;
use Ruya\App\Contracts\BackupRepositoryInterface;
use Ruya\Core\Logger;
use Ruya\Process\ProcessRunner;

class RestoreService
{
    private BackupRepositoryInterface $repo;

    /**
     * BUGFIX (Critical): $backupDir كانت مستخدمة بدون تعريف — تُسبب Undefined property.
     * تُهيَّأ في __construct من نفس مصدر BackupService.
     */
    private string $backupDir;

    public function __construct(BackupRepositoryInterface $repo)
    {
        $this->repo      = $repo;
        $this->backupDir = rtrim(
            $_ENV['BACKUP_DIR'] ?? getenv('BACKUP_DIR')
            ?: (defined('RUYA_ROOT') ? RUYA_ROOT : dirname(__DIR__, 2)) . '/storage/backups',
            '/'
        );
    }

    /**
     * استعادة قاعدة البيانات من نسخة احتياطية.
     * يُشغَّل فقط بعد تأكيد يدوي — لا يُشغَّل تلقائياً.
     *
     * @param int $backupId — ID من backup_logs
     * @param int $userId   — من أصدر أمر الاستعادة
     * @param bool $dryRun  — عرض ما سيحدث بدون تنفيذ
     */
    public function restoreDatabase(int $backupId, int $userId, bool $dryRun = false): array
    {
        $backup = $this->repo->getById($backupId);

        if (!$backup) {
            return ['success' => false, 'error' => 'Backup not found'];
        }
        if ($backup['backup_type'] !== 'database') {
            return ['success' => false, 'error' => 'This backup is not a database backup'];
        }
        if (!in_array($backup['status'], ['success', 'verified'])) {
            return ['success' => false, 'error' => "Backup status is '{$backup['status']}' — only success/verified allowed"];
        }

        $filepath = $backup['storage_path'];
        if (!file_exists($filepath)) {
            return ['success' => false, 'error' => "Backup file not found: {$filepath}"];
        }

        // ── Path Traversal: تحقق أن الملف داخل مجلد الـ backup ──
        $realFile    = realpath($filepath);
        $realBackDir = realpath($this->backupDir);
        if (!$realFile || !$realBackDir || !str_starts_with($realFile, $realBackDir)) {
            Logger::security('RESTORE_PATH_VIOLATION', ['path' => $filepath]);
            return ['success' => false, 'error' => 'مسار الملف غير صالح'];
        }

        // تحقق Checksum قبل الاستعادة
        if ($backup['checksum']) {
            $actual = hash_file('sha256', $filepath);
            if ($actual !== $backup['checksum']) {
                return ['success' => false, 'error' => 'Checksum mismatch — backup may be corrupted'];
            }
        }

        if ($dryRun) {
            return [
                'success'  => true,
                'dry_run'  => true,
                'message'  => "Would restore: {$backup['filename']} ({$backup['file_size_bytes']} bytes)",
                'backup'   => $backup,
            ];
        }

        // تسجيل الاستعادة
        $restoreId = $this->repo->logRestore([
            'backup_id'    => $backupId,
            'restored_by'  => $userId,
            'restore_type' => 'database',
            'notes'        => "Manual restore initiated by user #{$userId}",
        ]);

        Logger::warning('Database restore initiated', [
            'backup_id'  => $backupId,
            'file'       => $backup['filename'],
            'by_user'    => $userId,
        ]);

        // Audit: هذا حدث حرج
        try {
            AuditService::log('database.restore', 'backups', $backupId,
                null, ['filename' => $backup['filename']], 'critical');
        } catch (\Throwable) {}

        // الاستعادة
        // PHASE 1 FIX: gunzip | psql عبر ProcessRunner::pipe
        try {
            $pipeResult = ProcessRunner::pipe(
                ['gunzip'], ['-c', $filepath],
                ['psql'],   ['-h', DB_HOST, '-U', DB_USER, DB_NAME],
                ['PGPASSWORD' => DB_PASS],
                3600, // ساعة كحد أقصى للاستعادة
                'database_restore'
            );

            if (!$pipeResult->success()) {
                $this->repo->updateRestoreStatus($restoreId, 'failed', $pipeResult->stderr());
                Logger::error('Database restore failed', $pipeResult->toArray());
                return ['success' => false, 'error' => $pipeResult->stderr(), 'restore_id' => $restoreId];
            }
        } catch (\Throwable $e) {
            $this->repo->updateRestoreStatus($restoreId, 'failed', $e->getMessage());
            Logger::error('Database restore exception', ['error' => $e->getMessage()]);
            return ['success' => false, 'error' => $e->getMessage(), 'restore_id' => $restoreId];
        }

        $this->repo->updateRestoreStatus($restoreId, 'success');
        Logger::info('Database restore completed', ['backup_id' => $backupId, 'by' => $userId]);

        return [
            'success'    => true,
            'restore_id' => $restoreId,
            'backup'     => $backup,
            'message'    => 'Database restored successfully',
        ];
    }

    /**
     * استعادة الملفات المرفوعة
     */
    public function restoreUploads(int $backupId, int $userId, bool $dryRun = false): array
    {
        $backup = $this->repo->getById($backupId);

        if (!$backup || $backup['backup_type'] !== 'uploads') {
            return ['success' => false, 'error' => 'Invalid uploads backup'];
        }

        $filepath = $backup['storage_path'];
        if (!file_exists($filepath)) {
            return ['success' => false, 'error' => "Backup file not found: {$filepath}"];
        }

        // v18: نفس فحص path traversal الموجود في restoreDatabase() — كان
        // مفقوداً هنا (defense-in-depth، $filepath يأتي من عمود موثوق).
        $realFile    = realpath($filepath);
        $realBackDir = realpath($this->backupDir);
        if (!$realFile || !$realBackDir || !str_starts_with($realFile, $realBackDir)) {
            Logger::security('RESTORE_PATH_VIOLATION', ['path' => $filepath, 'type' => 'uploads']);
            return ['success' => false, 'error' => 'مسار الملف غير صالح'];
        }

        if ($dryRun) {
            return ['success' => true, 'dry_run' => true, 'backup' => $backup];
        }

        $restoreId = $this->repo->logRestore([
            'backup_id'    => $backupId,
            'restored_by'  => $userId,
            'restore_type' => 'uploads',
        ]);

        $uploadsDir = rtrim(UPLOAD_DIR, '/');
        // PHASE 1 FIX: tar عبر ProcessRunner
        try {
            $tarResult = ProcessRunner::run(
                'tar', ['-xzf', $filepath, '-C', $uploadsDir],
                [], 1800, 'uploads_restore'
            );
            if (!$tarResult->success()) {
                $this->repo->updateRestoreStatus($restoreId, 'failed', $tarResult->stderr());
                return ['success' => false, 'error' => $tarResult->stderr()];
            }
        } catch (\Throwable $e) {
            $this->repo->updateRestoreStatus($restoreId, 'failed', $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $this->repo->updateRestoreStatus($restoreId, 'success');
        AuditService::log('uploads.restore', 'backups', $backupId, null,
            ['filename' => $backup['filename']], 'critical');

        return ['success' => true, 'restore_id' => $restoreId];
    }
}
