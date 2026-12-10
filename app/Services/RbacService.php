<?php
// =====================================================
// app/Services/RbacService.php
// Business Logic للـ RBAC
// =====================================================
namespace Ruya\App\Services;

use Ruya\App\Repositories\RbacRepository;
use Ruya\App\Contracts\RbacRepositoryInterface;
use Ruya\Core\Logger;

class RbacService
{
    private RbacRepositoryInterface $repo;

    /** Cache لـ request واحد — يمنع queries متكررة */
    private array $cache = [];

    public function __construct(RbacRepositoryInterface $repo)
    {
        $this->repo = $repo;
    }

    // ── Core: هل المستخدم يملك الصلاحية؟ ─────────────

    /**
     * النقطة المركزية للتحقق من الصلاحيات.
     * 1. يتحقق من override شخصي (user_permissions)
     * 2. يتحقق من أدوار النظام الأساسية (rbac_roles)
     * 3. يتحقق من الأدوار الديناميكية المُسندة
     */
    public function userCan(int $userId, int $roleId, string $roleName, string $permission): bool
    {
        $cacheKey = "{$userId}:{$permission}";
        if (array_key_exists($cacheKey, $this->cache)) {
            return $this->cache[$cacheKey];
        }

        // ── 1. User-specific overrides ────────────────
        $overrides = $this->repo->getUserOverrides($userId);
        foreach ($overrides as $o) {
            if ($o['permission'] === $permission) {
                return $this->cache[$cacheKey] = (bool)$o['granted'];
            }
        }

        // ── 2. System role permissions (DB) ──────────
        $rolePerms = $this->getPermissionsForRole($roleName);
        if (in_array($permission, $rolePerms, true)) {
            return $this->cache[$cacheKey] = true;
        }

        // ── 3. Dynamic roles assigned to user ────────
        $dynamicRoles = $this->repo->getUserDynamicRoles($userId);
        foreach ($dynamicRoles as $role) {
            $dynPerms = $this->getPermissionsForRole($role['name']);
            if (in_array($permission, $dynPerms, true)) {
                return $this->cache[$cacheKey] = true;
            }
        }

        return $this->cache[$cacheKey] = false;
    }

    /** جلب كل permissions لـ role (مع in-memory cache) */
    public function getPermissionsForRole(string $roleName): array
    {
        if (!isset($this->cache["role:{$roleName}"])) {
            $this->cache["role:{$roleName}"] =
                $this->repo->getPermissionsForRole($roleName);
        }
        return $this->cache["role:{$roleName}"];
    }

    // ── Role Management ───────────────────────────────

    public function createRole(string $name, string $labelAr, int $createdBy, ?int $parentId = null): array
    {
        // تحقق من عدم تكرار الاسم
        $existing = $this->repo->getAllRoles();
        foreach ($existing as $r) {
            if ($r['name'] === $name) {
                return ['success' => false, 'message' => "الدور '{$name}' موجود مسبقاً"];
            }
        }

        $roleId = $this->repo->createRole($name, $labelAr, $parentId);
        if (!$roleId) {
            return ['success' => false, 'message' => 'فشل إنشاء الدور'];
        }

        Logger::info('RBAC: role created', [
            'role' => $name, 'by' => $createdBy,
        ]);

        return ['success' => true, 'role_id' => $roleId];
    }

    public function assignPermission(int $roleId, string $permKey, int $grantedBy): array
    {
        $perm = $this->repo->findPermissionByKey($permKey);
        if (!$perm) {
            return ['success' => false, 'message' => "الصلاحية '{$permKey}' غير موجودة"];
        }

        $ok = $this->repo->assignPermissionToRole($roleId, $perm['permission_id'], $grantedBy);
        if ($ok) {
            $this->clearCache();
            Logger::info('RBAC: permission assigned', [
                'role_id' => $roleId, 'permission' => $permKey, 'by' => $grantedBy,
            ]);
        }
        return ['success' => $ok];
    }

    public function revokePermission(int $roleId, string $permKey): array
    {
        $perm = $this->repo->findPermissionByKey($permKey);
        if (!$perm) {
            return ['success' => false, 'message' => "الصلاحية '{$permKey}' غير موجودة"];
        }

        $ok = $this->repo->revokePermissionFromRole($roleId, $perm['permission_id']);
        if ($ok) $this->clearCache();
        return ['success' => $ok];
    }

    public function assignRoleToUser(int $userId, int $roleId, int $assignedBy, ?string $expiresAt = null): array
    {
        $ok = $this->repo->assignRoleToUser($userId, $roleId, $assignedBy, $expiresAt);
        if ($ok) {
            $this->clearCache();
            Logger::info('RBAC: role assigned to user', [
                'user_id' => $userId, 'role_id' => $roleId, 'by' => $assignedBy,
            ]);
        }
        return ['success' => $ok];
    }

    public function getRoles(): array  { return $this->repo->getAllRoles(); }
    public function getPermissions(): array { return $this->repo->getAllPermissions(); }

    public function clearCache(): void { $this->cache = []; }
}
