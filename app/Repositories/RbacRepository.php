<?php
// =====================================================
// app/Repositories/RbacRepository.php
// كل DB access للـ RBAC في مكان واحد
// =====================================================
namespace Ruya\App\Repositories;

use Ruya\Core\Database;
use Ruya\App\Contracts\RbacRepositoryInterface;

class RbacRepository implements RbacRepositoryInterface
{
    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    // ── Permissions ───────────────────────────────────

    /** جلب كل صلاحيات role عبر جدول rbac_roles + role_permissions */
    public function getPermissionsForRole(string $roleName): array
    {
        $rows = $this->db->fetchAll(
            "SELECT p.key
             FROM permissions p
             INNER JOIN role_permissions rp ON rp.permission_id = p.permission_id
             INNER JOIN rbac_roles r        ON r.rbac_role_id   = rp.rbac_role_id
             WHERE r.name = ?",
            's', $roleName
        );
        return array_column($rows, 'key');
    }

    /** جلب صلاحيات user المخصصة (user_permissions) */
    public function getUserOverrides(int $userId): array
    {
        return $this->db->fetchAll(
            "SELECT permission, granted
             FROM user_permissions
             WHERE user_id = ?",
            'i', $userId
        );
    }

    /** جلب الأدوار الديناميكية المُسندة لمستخدم */
    public function getUserDynamicRoles(int $userId): array
    {
        return $this->db->fetchAll(
            "SELECT r.name, r.label_ar
             FROM rbac_roles r
             INNER JOIN user_rbac_roles ur ON ur.rbac_role_id = r.rbac_role_id
             WHERE ur.user_id = ?
               AND (ur.expires_at IS NULL OR ur.expires_at > NOW())",
            'i', $userId
        );
    }

    // ── Role Management ───────────────────────────────

    public function getAllRoles(): array
    {
        return $this->db->fetchAll(
            "SELECT rbac_role_id, name, label_ar, is_system,
                    (SELECT COUNT(*) FROM role_permissions rp
                     WHERE rp.rbac_role_id = r.rbac_role_id) AS permissions_count
             FROM rbac_roles r ORDER BY rbac_role_id"
        );
    }

    public function createRole(string $name, string $labelAr, ?int $parentId = null): int|false
    {
        $stmt = $this->db->query(
            "INSERT INTO rbac_roles (name, label_ar, parent_role_id)
             VALUES (?, ?, ?) RETURNING rbac_role_id",
            'ssi', $name, $labelAr, $parentId
        );
        $row = $stmt ? $stmt->fetch() : null;
        return $row ? (int)$row['rbac_role_id'] : false;
    }

    public function assignPermissionToRole(int $roleId, int $permId, int $grantedBy): bool
    {
        $result = $this->db->query(
            "INSERT INTO role_permissions (rbac_role_id, permission_id, granted_by)
             VALUES (?, ?, ?) ON CONFLICT DO NOTHING",
            'iii', $roleId, $permId, $grantedBy
        );
        return $result !== false;
    }

    public function revokePermissionFromRole(int $roleId, int $permId): bool
    {
        $result = $this->db->query(
            "DELETE FROM role_permissions
             WHERE rbac_role_id = ? AND permission_id = ?",
            'ii', $roleId, $permId
        );
        return $result !== false;
    }

    public function assignRoleToUser(int $userId, int $roleId, int $assignedBy, ?string $expiresAt = null): bool
    {
        $result = $this->db->query(
            "INSERT INTO user_rbac_roles (user_id, rbac_role_id, assigned_by, expires_at)
             VALUES (?, ?, ?, ?)
             ON CONFLICT (user_id, rbac_role_id) DO UPDATE
             SET expires_at = EXCLUDED.expires_at",
            'iiis', $userId, $roleId, $assignedBy, $expiresAt
        );
        return $result !== false;
    }

    public function revokeRoleFromUser(int $userId, int $roleId): bool
    {
        $result = $this->db->query(
            "DELETE FROM user_rbac_roles
             WHERE user_id = ? AND rbac_role_id = ?",
            'ii', $userId, $roleId
        );
        return $result !== false;
    }

    public function getAllPermissions(): array
    {
        return $this->db->fetchAll(
            "SELECT permission_id, key, label_ar, category
             FROM permissions ORDER BY category, key"
        );
    }

    public function findPermissionByKey(string $key): ?array
    {
        return $this->db->fetchOne(
            "SELECT permission_id, key, label_ar, category
             FROM permissions WHERE key = ?",
            's', $key
        ) ?: null;
    }
}
