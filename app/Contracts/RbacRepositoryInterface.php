<?php
namespace Ruya\App\Contracts;

interface RbacRepositoryInterface
{
    public function getPermissionsForRole(string $roleName): array;
    public function getUserOverrides(int $userId): array;
    public function getUserDynamicRoles(int $userId): array;
    public function getAllRoles(): array;
    public function createRole(string $name, string $labelAr, ?int $parentId): int|false;
    public function assignPermissionToRole(int $roleId, int $permId, int $grantedBy): bool;
    public function revokePermissionFromRole(int $roleId, int $permId): bool;
    public function assignRoleToUser(int $userId, int $roleId, int $assignedBy, ?string $expiresAt): bool;
    public function revokeRoleFromUser(int $userId, int $roleId): bool;
    public function getAllPermissions(): array;
    public function findPermissionByKey(string $key): ?array;
}
