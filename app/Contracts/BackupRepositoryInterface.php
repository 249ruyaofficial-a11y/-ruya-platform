<?php
namespace Ruya\App\Contracts;

interface BackupRepositoryInterface
{
    public function create(array $data): int|false;
    public function updateStatus(int $id, string $status, ?string $errorMsg): bool;
    public function markVerified(int $id): bool;
    public function getRecent(int $limit): array;
    public function getById(int $id): ?array;
    public function getLatestSuccessful(string $type): ?array;
    public function deleteExpired(): int;
    public function logRestore(array $data): int|false;
    public function updateRestoreStatus(int $id, string $status, ?string $error): bool;
}
