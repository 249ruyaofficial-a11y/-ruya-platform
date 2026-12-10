<?php
// =====================================================
// src/Tenant/TenantAwareRepository.php
// PHASE 2 — Tenant-Safe Repository Base
//
// كل Repository يرث من هذا الـ class يحصل على
// Tenant Isolation تلقائي في كل استعلام.
// =====================================================
namespace Ruya\Tenant;

use Ruya\Core\{Database, Logger};

abstract class TenantAwareRepository
{
    protected Database $db;

    /** اسم الجدول */
    protected string $table;

    /** اسم الـ Primary Key */
    protected string $pk;

    /** هل يستخدم الجدول institution_id مباشرة */
    protected bool $tenanted = true;

    /** JOIN path للـ tenant scope (إذا كان institution_id في جدول آخر) */
    protected ?string $tenantJoin = null;

    /** اسم العمود في الجدول الذي يحمل institution_id */
    protected string $tenantColumn = 'institution_id';

    /** soft delete */
    protected bool $softDelete = true;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    // ── Tenant Scope ────────────────────────────────

    /**
     * يُعيد SQL fragment للـ tenant scope.
     * يُحوّل null → '' (لـ Owner/Admin).
     */
    protected function tenantWhere(string $prefix = 'AND'): array
    {
        if (!$this->tenanted) return ['sql' => '', 'params' => [], 'types' => ''];

        $clause = TenantContext::sqlClause(
            $this->table . '.' . $this->tenantColumn,
            $prefix
        );

        return $clause;
    }

    /**
     * التحقق من أن Row ينتمي للـ tenant.
     */
    protected function assertRowOwnership(array $row, string $context = ''): void
    {
        if (!$this->tenanted) return;
        $instId = (int)($row[$this->tenantColumn] ?? 0);
        TenantContext::assertOwns($instId, $context ?: $this->table);
    }

    // ── CRUD مع Tenant Isolation ────────────────────

    /**
     * البحث بـ ID مع التحقق من الـ tenant.
     */
    public function find(int $id): ?array
    {
        $tenant = $this->tenantWhere('AND');
        $softDeleteClause = $this->softDelete ? "AND {$this->table}.deleted_at IS NULL" : '';

        $row = $this->db->fetchOne(
            "SELECT {$this->table}.* FROM {$this->table}
             WHERE {$this->table}.{$this->pk} = ?
             {$tenant['sql']}
             {$softDeleteClause}
             LIMIT 1",
            'i' . $tenant['types'],
            $id, ...$tenant['params']
        );

        return $row ?: null;
    }

    /**
     * جميع الصفوف للـ tenant الحالي.
     */
    public function all(
        int    $limit  = 50,
        int    $offset = 0,
        string $order  = 'created_at DESC'
    ): array {
        // Column whitelist لـ ORDER BY
        $safeOrder = $this->sanitizeOrderBy($order);

        $tenant     = $this->tenantWhere('AND');
        $whereStart = $this->tenanted && TenantContext::id() !== null
            ? "WHERE {$this->table}.{$this->tenantColumn} = ?"
            : '';

        $softDeleteClause = $this->softDelete ? " AND {$this->table}.deleted_at IS NULL" : '';

        if ($whereStart) {
            return $this->db->fetchAll(
                "SELECT {$this->table}.* FROM {$this->table}
                 {$whereStart}
                 {$softDeleteClause}
                 ORDER BY {$safeOrder}
                 LIMIT ? OFFSET ?",
                'iii',
                TenantContext::id(), $limit, $offset
            );
        }

        return $this->db->fetchAll(
            "SELECT {$this->table}.* FROM {$this->table}
             WHERE 1=1 {$softDeleteClause}
             ORDER BY {$safeOrder}
             LIMIT ? OFFSET ?",
            'ii', $limit, $offset
        );
    }

    /**
     * إنشاء row — يُضيف institution_id تلقائياً.
     */
    public function create(array $data): int|false
    {
        // أضف institution_id إذا لم يكن موجوداً
        if ($this->tenanted && !isset($data[$this->tenantColumn])) {
            $tid = TenantContext::id();
            if ($tid !== null) {
                $data[$this->tenantColumn] = $tid;
            }
        }

        $columns = array_keys($data);
        $values  = array_values($data);
        $types   = str_repeat('s', count($values));

        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $colStr       = implode(', ', $columns);

        return $this->db->insert(
            "INSERT INTO {$this->table} ({$colStr}) VALUES ({$placeholders})",
            $types, ...$values
        );
    }

    /**
     * تحديث row مع التحقق من الـ tenant.
     */
    public function update(int $id, array $data): bool
    {
        // تحقق من ملكية الـ row أولاً
        $existing = $this->find($id);
        if (!$existing) return false;

        $sets   = [];
        $values = [];
        $types  = '';

        foreach ($data as $col => $val) {
            // منع تعديل الـ pk أو institution_id
            if (in_array($col, [$this->pk, $this->tenantColumn], true)) continue;
            $sets[]   = "{$col} = ?";
            $values[] = $val;
            $types   .= 's';
        }

        if (!$sets) return false;

        $tenant = $this->tenantWhere('AND');
        $values[] = $id;
        $types   .= 'i';

        $affected = $this->db->query(
            "UPDATE {$this->table}
             SET " . implode(', ', $sets) . ", updated_at = NOW()
             WHERE {$this->pk} = ? {$tenant['sql']}",
            $types . $tenant['types'],
            ...array_merge($values, $tenant['params'])
        );

        return $affected !== false;
    }

    /**
     * حذف ناعم مع التحقق من الـ tenant.
     */
    public function delete(int $id): bool
    {
        $existing = $this->find($id);
        if (!$existing) return false;

        $tenant = $this->tenantWhere('AND');

        if ($this->softDelete) {
            $this->db->query(
                "UPDATE {$this->table}
                 SET deleted_at = NOW()
                 WHERE {$this->pk} = ? {$tenant['sql']}",
                'i' . $tenant['types'],
                $id, ...$tenant['params']
            );
        } else {
            $this->db->query(
                "DELETE FROM {$this->table}
                 WHERE {$this->pk} = ? {$tenant['sql']}",
                'i' . $tenant['types'],
                $id, ...$tenant['params']
            );
        }

        return true;
    }

    /**
     * COUNT مع الـ tenant scope.
     */
    public function count(string $where = '1=1', string $types = '', mixed ...$params): int
    {
        $tenant = $this->tenantWhere('AND');

        return $this->db->count(
            "SELECT COUNT(*) FROM {$this->table}
             WHERE {$where} {$tenant['sql']}",
            $types . $tenant['types'],
            ...array_merge($params, $tenant['params'])
        );
    }

    // ── Helpers ─────────────────────────────────────

    /**
     * Column whitelist لـ ORDER BY.
     * يمنع SQL injection في الترتيب.
     */
    protected function sanitizeOrderBy(string $order): string
    {
        $allowed = [
            'created_at', 'updated_at', 'deleted_at',
            $this->pk, 'title', 'name', 'status',
            'is_published', 'is_active', 'score',
        ];

        $parts = explode(',', $order);
        $safe  = [];

        foreach ($parts as $part) {
            $part  = trim($part);
            $words = explode(' ', $part);
            $col   = $words[0] ?? '';
            $dir   = strtoupper($words[1] ?? 'ASC');

            // منع أي شيء غير موجود في الـ whitelist
            if (in_array($col, $allowed, true) && in_array($dir, ['ASC', 'DESC'], true)) {
                $safe[] = "{$col} {$dir}";
            }
        }

        return $safe ? implode(', ', $safe) : "{$this->pk} DESC";
    }
}
