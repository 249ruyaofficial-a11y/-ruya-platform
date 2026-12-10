<?php
// =====================================================
// app/Models/UserModel.php
// =====================================================
require_once __DIR__ . '/BaseModel.php';

use Ruya\Tenant\TenantContext;

class UserModel extends BaseModel {
    protected string $table = 'users';
    protected string $pk    = 'user_id';

    public function find(int $id): ?array {
        $tenantId = TenantContext::id();
        $scope = $tenantId !== null
            ? ' AND EXISTS (SELECT 1 FROM institution_users iu WHERE iu.user_id=u.user_id AND iu.institution_id=?)'
            : '';
        $params = $tenantId !== null ? [$id, $tenantId] : [$id];
        $types = $tenantId !== null ? 'ii' : 'i';
        return $this->db->fetchOne(
            "SELECT u.* FROM users u WHERE u.user_id=? AND u.deleted_at IS NULL{$scope} LIMIT 1",
            $types, ...$params
        );
    }

    public function update(int $id, array $data): bool {
        if (!$this->find($id)) return false;
        $tenantId = TenantContext::id();
        if ($tenantId !== null) {
            $belongs = $this->db->fetchOne(
                'SELECT 1 FROM institution_users WHERE user_id=? AND institution_id=? LIMIT 1',
                'ii', $id, $tenantId
            );
            if (!$belongs) return false;
        }
        return parent::update($id, $data);
    }

    public function delete(int $id): bool {
        return $this->softDelete($id);
    }

    public function findByEmail(string $email): ?array {
        return $this->db->fetchOne(
            "SELECT u.user_id, u.username, u.email, u.phone, u.role_id, u.is_active, u.avatar_url, u.last_login, u.last_ip, u.created_at, u.password, r.role_name, r.role_label
             FROM users u JOIN roles r ON u.role_id=r.role_id
             WHERE u.email=? AND u.is_active=TRUE LIMIT 1",
            's', $email
        );
    }

    public function findWithRole(int $id): ?array {
        $tenantId = TenantContext::id();
        $tenantSql = $tenantId !== null
            ? ' AND EXISTS (SELECT 1 FROM institution_users iu WHERE iu.user_id=u.user_id AND iu.institution_id=?)'
            : '';
        $params = $tenantId !== null ? [$id, $tenantId] : [$id];
        $types = $tenantId !== null ? 'ii' : 'i';
        return $this->db->fetchOne(
            "SELECT u.user_id, u.username, u.email, u.phone, u.role_id, u.is_active, u.avatar_url, u.last_login, u.last_ip, u.created_at, r.role_name, r.role_label
             FROM users u JOIN roles r ON u.role_id=r.role_id
             WHERE u.user_id=? AND u.deleted_at IS NULL{$tenantSql} LIMIT 1",
            $types, ...$params
        );
    }

    public function invalidateCache(int $id): void
    {
        // User details are intentionally not cached: a user may belong to
        // multiple institutions and tenant-key invalidation would be incomplete.
    }

    public function allWithRoles(int $limit = 200): array {
        $tenantId = TenantContext::id();
        $scope = $tenantId !== null
            ? 'AND EXISTS (SELECT 1 FROM institution_users iu WHERE iu.user_id=u.user_id AND iu.institution_id=?)'
            : '';
        $types = $tenantId !== null ? 'ii' : 'i';
        $params = $tenantId !== null ? [$tenantId, $limit] : [$limit];
        return $this->db->fetchAll(
            "SELECT u.user_id, u.username, u.email, u.phone, u.role_id, u.is_active, u.avatar_url, u.last_login, u.last_ip, u.created_at, r.role_label
             FROM users u JOIN roles r ON u.role_id=r.role_id
             WHERE u.deleted_at IS NULL\n             {$scope}
             ORDER BY u.created_at DESC LIMIT ?",
            $types, ...$params
        );
    }

    public function emailExists(string $email, int $excludeId = 0): bool {
        $user = $this->db->fetchOne(
            "SELECT user_id FROM users WHERE email=? AND user_id!=? LIMIT 1",
            'si', $email, $excludeId
        );
        return (bool)$user;
    }

    public function setActive(int $id, bool $active): bool {
        // PostgreSQL BOOLEAN — نستخدم literal TRUE/FALSE بدلاً من 1/0
        $literal = $active ? 'TRUE' : 'FALSE';
        $tenantId = TenantContext::id();
        $scope = $tenantId !== null
            ? ' AND EXISTS (SELECT 1 FROM institution_users iu WHERE iu.user_id=users.user_id AND iu.institution_id=?)'
            : '';
        $params = $tenantId !== null ? [$id, $tenantId] : [$id];
        $types = $tenantId !== null ? 'ii' : 'i';
        $result = $this->db->query(
            "UPDATE users SET is_active={$literal} WHERE user_id=? AND deleted_at IS NULL{$scope}",
            $types, ...$params
        );
        return $result !== false;
    }

    public function changeRole(int $id, int $roleId): bool {
        $result = $this->update($id, ['role_id' => $roleId]);
        if ($result) $this->invalidateCache($id);
        return $result;
    }

    public function countByRole(int $roleId): int {
        $tenantId = TenantContext::id();
        $scope = $tenantId !== null
            ? ' AND EXISTS (SELECT 1 FROM institution_users iu WHERE iu.user_id=users.user_id AND iu.institution_id=?)'
            : '';
        $params = $tenantId !== null ? [$roleId, $tenantId] : [$roleId];
        $types = $tenantId !== null ? 'ii' : 'i';
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS total FROM users WHERE role_id=? AND deleted_at IS NULL{$scope}",
            $types, ...$params
        );
        return (int)($row['total'] ?? 0);
    }

    public function updateLastLogin(int $id, string $ip): void {
        $this->db->query(
            "UPDATE users SET last_login=NOW(), last_ip=? WHERE user_id=?",
            'si', $ip, $id
        );
    }

    /**
     * create() — يُستدعى من users API endpoint
     * يُعيد user_id الجديد
     */
    public function create(array $data): int {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && in_array((int)($data['role_id'] ?? ROLE_STUDENT), [ROLE_OWNER, ROLE_ADMIN], true)) {
            throw new \RuntimeException('Tenant administrators cannot create platform-level accounts');
        }

        return $this->db->transaction(function () use ($data, $tenantId): int {
            $id = parent::create($data);
            if (!$id) throw new \RuntimeException('Failed to create user');

            if ($tenantId !== null) {
                $roleInInstitution = match ((int)($data['role_id'] ?? ROLE_STUDENT)) {
                    ROLE_INSTITUTION => 'admin',
                    ROLE_TEACHER => 'teacher',
                    ROLE_PARENT => 'parent',
                    default => 'student',
                };
                $linked = $this->db->query(
                    'INSERT INTO institution_users (institution_id, user_id, role_in_inst) VALUES (?, ?, ?) ON CONFLICT (institution_id, user_id) DO NOTHING',
                    'iis', $tenantId, $id, $roleInInstitution
                );
                if ($linked === false) {
                    throw new \RuntimeException('Failed to link the new user to the current institution');
                }
            }
            return $id;
        });
    }

    /**
     * Soft delete — يضع deleted_at بدل حذف حقيقي
     */
    public function softDelete(int $id): bool {
        $tenantId = TenantContext::id();
        $scope = $tenantId !== null
            ? ' AND EXISTS (SELECT 1 FROM institution_users iu WHERE iu.user_id=users.user_id AND iu.institution_id=?)'
            : '';
        $params = $tenantId !== null ? [$id, $tenantId] : [$id];
        $types = $tenantId !== null ? 'ii' : 'i';
        $result = $this->db->query(
            "UPDATE users SET deleted_at=NOW(), is_active=FALSE WHERE user_id=?{$scope}",
            $types, ...$params
        );
        $this->invalidateCache($id);
        return $result !== false;
    }

    /**
     * Update profile fields safely
     */
    public function updateProfile(int $id, array $allowed): bool {
        $whitelist = ['username', 'full_name', 'phone', 'avatar_url'];
        $data = array_intersect_key($allowed, array_flip($whitelist));
        if (empty($data)) return false;
        $result = $this->update($id, $data);
        if ($result) $this->invalidateCache($id);
        return $result;
    }

    /**
     * Search users — uses FTS vector (migration 017)
     */
    public function search(string $q, int $limit = 20, ?int $roleId = null): array {
        $where  = ["u.deleted_at IS NULL"];
        $types  = '';
        $params = [];

        if ($q) {
            $where[]  = "(u.fts_vector @@ plainto_tsquery('simple',?) OR u.username ILIKE ?)";
            $types   .= 'ss';
            $params[] = $q;
            $params[] = '%' . $q . '%';
        }
        if ($roleId) {
            $where[]  = 'u.role_id=?';
            $types   .= 'i';
            $params[] = $roleId;
        }

        $tenantId = TenantContext::id();
        if ($tenantId !== null) {
            $where[] = 'EXISTS (SELECT 1 FROM institution_users iu WHERE iu.user_id=u.user_id AND iu.institution_id=?)';
            $types .= 'i';
            $params[] = $tenantId;
        }
        $whereSQL = 'WHERE ' . implode(' AND ', $where);
        return $this->db->fetchAll(
            "SELECT u.user_id, u.username, u.full_name, u.email, u.role_id,
             u.is_active, u.avatar_url, r.role_label
             FROM users u JOIN roles r ON u.role_id=r.role_id
             $whereSQL
             ORDER BY u.username LIMIT ?",
            $types . 'i', ...array_merge($params, [$limit])
        );
    }

}
