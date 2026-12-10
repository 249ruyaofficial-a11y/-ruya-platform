<?php
namespace Ruya\App\Repositories;

use Ruya\Core\Database;
use Ruya\App\Contracts\BackupRepositoryInterface;

class BackupRepository implements BackupRepositoryInterface
{
    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    public function create(array $data): int|false
    {
        $stmt = $this->db->query(
            "INSERT INTO backup_logs
                (backup_type, filename, file_size_bytes, checksum,
                 storage, storage_path, status, expires_at, created_by)
             VALUES (?,?,?,?,?,?,?,?,?)
             RETURNING backup_id",
            'silssssss',
            $data['backup_type'], $data['filename'],
            $data['file_size_bytes'] ?? null, $data['checksum'] ?? null,
            $data['storage'] ?? 'local', $data['storage_path'] ?? null,
            $data['status'] ?? 'pending',
            $data['expires_at'] ?? null, $data['created_by'] ?? 'cron'
        );
        $row = $stmt ? $stmt->fetch() : null;
        return $row ? (int)$row['backup_id'] : false;
    }

    public function updateStatus(int $id, string $status, ?string $errorMsg = null): bool
    {
        return $this->db->query(
            "UPDATE backup_logs
             SET status = ?, error_msg = ?, completed_at = NOW()
             WHERE backup_id = ?",
            'ssi', $status, $errorMsg, $id
        ) !== false;
    }

    public function markVerified(int $id): bool
    {
        return $this->db->query(
            "UPDATE backup_logs SET verified_at = NOW(), status = 'verified'
             WHERE backup_id = ?",
            'i', $id
        ) !== false;
    }

    public function getRecent(int $limit = 20): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM backup_logs ORDER BY started_at DESC LIMIT ?",
            'i', $limit
        );
    }

    public function getById(int $id): ?array
    {
        return $this->db->fetchOne(
            "SELECT * FROM backup_logs WHERE backup_id = ?", 'i', $id
        ) ?: null;
    }

    public function getLatestSuccessful(string $type = 'database'): ?array
    {
        return $this->db->fetchOne(
            "SELECT * FROM backup_logs
             WHERE backup_type = ? AND status IN ('success','verified')
             ORDER BY completed_at DESC LIMIT 1",
            's', $type
        ) ?: null;
    }

    public function deleteExpired(): int
    {
        $stmt = $this->db->query(
            "DELETE FROM backup_logs
             WHERE expires_at < NOW() AND status != 'pending'
             RETURNING backup_id"
        );
        return $stmt ? $stmt->rowCount() : 0;
    }

    public function logRestore(array $data): int|false
    {
        $stmt = $this->db->query(
            "INSERT INTO restore_logs
                (backup_id, restored_by, restore_type, status, notes)
             VALUES (?,?,?,?,?)
             RETURNING restore_id",
            'iiiss',
            $data['backup_id'] ?? null, $data['restored_by'] ?? null,
            $data['restore_type'], $data['status'] ?? 'pending',
            $data['notes'] ?? null
        );
        $row = $stmt ? $stmt->fetch() : null;
        return $row ? (int)$row['restore_id'] : false;
    }

    public function updateRestoreStatus(int $id, string $status, ?string $error = null): bool
    {
        return $this->db->query(
            "UPDATE restore_logs
             SET status = ?, error_msg = ?, completed_at = NOW()
             WHERE restore_id = ?",
            'ssi', $status, $error, $id
        ) !== false;
    }
}
