<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;
use Ruya\App\Services\BackupService;
use Ruya\App\Contracts\BackupRepositoryInterface;

class BackupServiceTest extends TestCase
{
    private function makeRepo(array &$log = []): BackupRepositoryInterface
    {
        return new class($log) implements BackupRepositoryInterface {
            private int $nextId = 1;
            public function __construct(private array &$log) {}
            public function create(array $d): int|false { $this->log[] = $d; return $this->nextId++; }
            public function updateStatus(int $id, string $s, ?string $e): bool { $this->log[] = compact('id','s','e'); return true; }
            public function markVerified(int $id): bool { return true; }
            public function getRecent(int $l): array { return []; }
            public function getById(int $id): ?array { return ['backup_id'=>$id,'filename'=>'db_test.sql.gz','status'=>'success','backup_type'=>'database','storage_path'=>'/tmp/db_test.sql.gz','checksum'=>null,'file_size_bytes'=>1000]; }
            public function getLatestSuccessful(string $t): ?array { return null; }
            public function deleteExpired(): int { return 0; }
            public function logRestore(array $d): int|false { return 1; }
            public function updateRestoreStatus(int $i, string $s, ?string $e): bool { return true; }
        };
    }

    // ── getStatus() ───────────────────────────────────

    public function test_get_status_returns_required_keys(): void
    {
        $log = [];
        $svc = new BackupService($this->makeRepo($log));
        $status = $svc->getStatus();

        $this->assertArrayHasKey('latest_database_backup', $status);
        $this->assertArrayHasKey('latest_uploads_backup',  $status);
        $this->assertArrayHasKey('recent_backups',         $status);
        $this->assertArrayHasKey('backup_dir_exists',      $status);
        $this->assertArrayHasKey('backup_dir_writable',    $status);
    }

    // ── cleanExpired() ────────────────────────────────

    public function test_clean_expired_returns_integer(): void
    {
        $log = [];
        $svc = new BackupService($this->makeRepo($log));
        $this->assertIsInt($svc->cleanExpired());
    }

    // ── verifyBackup() — file not found ───────────────

    public function test_verify_fails_when_file_missing(): void
    {
        $repo = new class implements BackupRepositoryInterface {
            public function create(array $d): int|false { return 1; }
            public function updateStatus(int $i, string $s, ?string $e): bool { return true; }
            public function markVerified(int $i): bool { return true; }
            public function getRecent(int $l): array { return []; }
            public function getById(int $id): ?array {
                return ['backup_id'=>$id,'storage_path'=>'/nonexistent/file.sql.gz',
                        'status'=>'success','checksum'=>null,'backup_type'=>'database'];
            }
            public function getLatestSuccessful(string $t): ?array { return null; }
            public function deleteExpired(): int { return 0; }
            public function logRestore(array $d): int|false { return 1; }
            public function updateRestoreStatus(int $i, string $s, ?string $e): bool { return true; }
        };

        $svc    = new BackupService($repo);
        $result = $svc->verifyBackup(1);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not found', $result['error']);
    }

    // ── verifyBackup() — not found in DB ──────────────

    public function test_verify_fails_when_backup_not_in_db(): void
    {
        $repo = new class implements BackupRepositoryInterface {
            public function create(array $d): int|false { return 1; }
            public function updateStatus(int $i, string $s, ?string $e): bool { return true; }
            public function markVerified(int $i): bool { return true; }
            public function getRecent(int $l): array { return []; }
            public function getById(int $id): ?array { return null; }
            public function getLatestSuccessful(string $t): ?array { return null; }
            public function deleteExpired(): int { return 0; }
            public function logRestore(array $d): int|false { return 1; }
            public function updateRestoreStatus(int $i, string $s, ?string $e): bool { return true; }
        };

        $svc    = new BackupService($repo);
        $result = $svc->verifyBackup(999);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not found', $result['error']);
    }
}
