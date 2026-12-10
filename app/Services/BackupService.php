<?php
// =====================================================
// app/Services/BackupService.php
// يُنسّق عملية النسخ الاحتياطي ويسجّلها في DB
// الـ shell work تبقى في scripts/backup.sh
// =====================================================
namespace Ruya\App\Services;

use Ruya\App\Repositories\BackupRepository;
use Ruya\App\Contracts\BackupRepositoryInterface;
use Ruya\Core\Logger;
use Ruya\Process\ProcessRunner;

class BackupService
{
    private BackupRepositoryInterface $repo;

    private string $backupDir;
    private string $uploadsDir;
    private string $dbName;
    private string $dbUser;
    private string $dbHost;
    private string $dbPass;
    private int    $keepDays;

    public function __construct(BackupRepositoryInterface $repo)
    {
        $this->repo       = $repo;
        $this->backupDir  = rtrim($_ENV['BACKUP_DIR'] ?? getenv('BACKUP_DIR')
                             ?: (RUYA_ROOT . '/storage/backups'), '/');
        $this->uploadsDir = rtrim(UPLOAD_DIR, '/');
        $this->dbName     = DB_NAME;
        $this->dbUser     = DB_USER;
        $this->dbHost     = DB_HOST;
        $this->dbPass     = DB_PASS;
        $this->keepDays   = (int)($_ENV['BACKUP_KEEP_DAYS'] ?? getenv('BACKUP_KEEP_DAYS') ?: 14);
    }

    // ── Database Backup ────────────────────────────────

    public function backupDatabase(string $createdBy = 'system'): array
    {
        @mkdir($this->backupDir, 0750, true);

        $date     = date('Ymd_His');
        $filename = "db_{$date}.sql.gz";
        $filepath = "{$this->backupDir}/{$filename}";

        $backupId = $this->repo->create([
            'backup_type' => 'database',
            'filename'    => $filename,
            'storage'     => 'local',
            'storage_path'=> $filepath,
            'status'      => 'pending',
            'created_by'  => $createdBy,
            'expires_at'  => date('Y-m-d H:i:s', strtotime("+{$this->keepDays} days")),
        ]);

        // PHASE 1 FIX: استخدام ProcessRunner بدلاً من exec() المباشر
        // pg_dump | gzip عبر pipe آمن مع whitelist validation
        try {
            $result = ProcessRunner::pipe(
                ['pg_dump'], [
                    '-h', $this->dbHost,
                    '-U', $this->dbUser,
                    '--no-password', '--no-owner', '--no-acl',
                    $this->dbName,
                ],
                ['gzip'], ['-9', '--stdout'],
                ['PGPASSWORD' => $this->dbPass],
                600, // 10 min timeout
                'database_backup'
            );

            if (!$result->success() || !file_exists($filepath)) {
                $this->repo->updateStatus($backupId, 'failed', $result->stderr());
                Logger::error('Database backup failed', $result->toArray());
                return ['success' => false, 'error' => $result->stderr(), 'backup_id' => $backupId];
            }
        } catch (\Throwable $e) {
            $this->repo->updateStatus($backupId, 'failed', $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage(), 'backup_id' => $backupId];
        }

        // تحقق من سلامة الملف عبر ProcessRunner
        try {
            $integrityResult = ProcessRunner::run('gzip', ['-t', $filepath], [], 60, 'backup_verify');
            if (!$integrityResult->success()) {
                $this->repo->updateStatus($backupId, 'failed', 'Integrity check failed');
                Logger::error('Database backup corrupted', ['file' => $filepath]);
                return ['success' => false, 'error' => 'Backup file corrupted', 'backup_id' => $backupId];
            }
        } catch (\Throwable $e) {
            $this->repo->updateStatus($backupId, 'failed', $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage(), 'backup_id' => $backupId];
        }

        $size     = filesize($filepath);
        $checksum = hash_file('sha256', $filepath);

        $this->db()->query(
            "UPDATE backup_logs SET file_size_bytes=?, checksum=?, status='success', completed_at=NOW()
             WHERE backup_id=?",
            'lsi', $size, $checksum, $backupId
        );

        // Upload to S3 if configured
        $s3Result = $this->uploadToS3($filepath, "backups/db/{$filename}");

        Logger::info('Database backup completed', [
            'file' => $filename, 'size' => $size, 'backup_id' => $backupId,
        ]);

        return [
            'success'   => true,
            'backup_id' => $backupId,
            'filename'  => $filename,
            'size'      => $size,
            'checksum'  => $checksum,
            's3'        => $s3Result,
        ];
    }

    // ── Uploads Backup ─────────────────────────────────

    public function backupUploads(string $createdBy = 'system'): array
    {
        if (!is_dir($this->uploadsDir)) {
            return ['success' => false, 'error' => 'Uploads directory not found'];
        }

        @mkdir($this->backupDir, 0750, true);

        $date     = date('Ymd_His');
        $filename = "uploads_{$date}.tar.gz";
        $filepath = "{$this->backupDir}/{$filename}";

        $backupId = $this->repo->create([
            'backup_type' => 'uploads',
            'filename'    => $filename,
            'storage'     => 'local',
            'storage_path'=> $filepath,
            'status'      => 'pending',
            'created_by'  => $createdBy,
            'expires_at'  => date('Y-m-d H:i:s', strtotime("+{$this->keepDays} days")),
        ]);

        // PHASE 1 FIX: tar عبر ProcessRunner
        try {
            $tarResult = ProcessRunner::run(
                'tar', ['-czf', $filepath, '-C', $this->uploadsDir, '.'],
                [], 1800, 'uploads_backup'
            );
            if (!$tarResult->success() || !file_exists($filepath)) {
                $error = $tarResult->stderr();
                $this->repo->updateStatus($backupId, 'failed', $error);
                return ['success' => false, 'error' => $error, 'backup_id' => $backupId];
            }
        } catch (\Throwable $e) {
            $this->repo->updateStatus($backupId, 'failed', $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage(), 'backup_id' => $backupId];
        }

        $size     = filesize($filepath);
        $checksum = hash_file('sha256', $filepath);

        $this->db()->query(
            "UPDATE backup_logs SET file_size_bytes=?, checksum=?, status='success', completed_at=NOW()
             WHERE backup_id=?",
            'lsi', $size, $checksum, $backupId
        );

        $this->uploadToS3($filepath, "backups/uploads/{$filename}");

        return ['success' => true, 'backup_id' => $backupId, 'filename' => $filename, 'size' => $size];
    }

    // ── Full Backup ────────────────────────────────────

    public function backupFull(string $createdBy = 'system'): array
    {
        $db      = $this->backupDatabase($createdBy);
        $uploads = $this->backupUploads($createdBy);

        return [
            'success'  => $db['success'] && $uploads['success'],
            'database' => $db,
            'uploads'  => $uploads,
        ];
    }

    // ── Verify ────────────────────────────────────────

    public function verifyBackup(int $backupId): array
    {
        $backup = $this->repo->getById($backupId);
        if (!$backup) return ['success' => false, 'error' => 'Backup not found'];

        $filepath = $backup['storage_path'];
        if (!file_exists($filepath)) {
            return ['success' => false, 'error' => 'Backup file not found on disk'];
        }

        // تحقق من الـ checksum
        $actualChecksum = hash_file('sha256', $filepath);
        if ($backup['checksum'] && $actualChecksum !== $backup['checksum']) {
            return ['success' => false, 'error' => 'Checksum mismatch — backup may be corrupted'];
        }

        // PHASE 1 FIX: gzip verify عبر ProcessRunner
        $ext = pathinfo($filepath, PATHINFO_EXTENSION);
        if ($ext === 'gz') {
            try {
                $vResult = ProcessRunner::run('gzip', ['-t', $filepath], [], 60, 'backup_verify');
                if (!$vResult->success()) {
                    return ['success' => false, 'error' => 'Gzip integrity check failed'];
                }
            } catch (\Throwable $e) {
                return ['success' => false, 'error' => $e->getMessage()];
            }
        }

        $this->repo->markVerified($backupId);
        return ['success' => true, 'checksum' => $actualChecksum];
    }

    // ── Status ────────────────────────────────────────

    public function getStatus(): array
    {
        $latest_db      = $this->repo->getLatestSuccessful('database');
        $latest_uploads = $this->repo->getLatestSuccessful('uploads');
        $recent         = $this->repo->getRecent(10);

        return [
            'latest_database_backup' => $latest_db,
            'latest_uploads_backup'  => $latest_uploads,
            'recent_backups'         => $recent,
            'backup_dir_exists'      => is_dir($this->backupDir),
            'backup_dir_writable'    => is_writable($this->backupDir),
        ];
    }

    public function cleanExpired(): int
    {
        return $this->repo->deleteExpired();
    }

    // ── S3 Upload ─────────────────────────────────────

    private function uploadToS3(string $localPath, string $s3Key): ?array
    {
        $bucket = $_ENV['S3_BUCKET'] ?? getenv('S3_BUCKET') ?: '';
        if (!$bucket) return null;

        // تحقق من وجود aws CLI عبر is_executable بدلاً من backtick
        $awsPaths = ['/usr/bin/aws', '/usr/local/bin/aws', '/bin/aws'];
        $awsFound = false;
        foreach ($awsPaths as $p) { if (is_executable($p)) { $awsFound = true; break; } }
        if (!$awsFound) return null;

        // PHASE 1 FIX: aws عبر ProcessRunner
        try {
            $r = ProcessRunner::run(
                'aws', ['s3', 'cp', $localPath, "s3://{$bucket}/{$s3Key}"],
                [], 300, 's3_upload'
            );
            return ['success' => $r->success(), 'key' => $s3Key, 'bucket' => $bucket];
        } catch (\Throwable $e) {
            Logger::warning('S3 upload failed', ['error' => $e->getMessage(), 'key' => $s3Key]);
            return ['success' => false, 'key' => $s3Key];
        }
    }

    private function db(): \Ruya\Core\Database
    {
        return \Ruya\Core\Database::getInstance();
    }
}
