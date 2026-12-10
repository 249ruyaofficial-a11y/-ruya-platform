<?php
namespace Ruya\App\Contracts;

interface NotificationRepositoryInterface
{
    public function insert(array $data): int|false;
    public function findForUser(int $userId, bool $unreadOnly, bool $includeArchived, int $limit, int $offset): array;
    public function countForUser(int $userId, bool $unreadOnly): int;
    public function markRead(int $notifId, int $userId): bool;
    public function markAllRead(int $userId): int;
    public function archive(int $notifId, int $userId): bool;
    public function archiveAllRead(int $userId): int;
    public function delete(int $notifId, int $userId): bool;
    public function bulkInsert(array $rows): int;
    public function getUsersForBroadcast(?int $institutionId, ?int $roleId): array;
}
