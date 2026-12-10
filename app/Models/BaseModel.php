<?php
use Ruya\Tenant\TenantContext;
// =====================================================
// app/Models/BaseModel.php — PostgreSQL-native version
// =====================================================
// التحسينات في هذه النسخة:
//   - Tenant Scope تلقائي: عند $tenanted=true كل
//     query تُقيَّد بـ institution_id تلقائياً.
//   - RETURNING {pk} لـ PostgreSQL-safe lastInsertId
//   - Soft-delete support
// =====================================================

abstract class BaseModel {
    protected Database $db;
    protected string   $table      = '';
    protected string   $pk         = 'id';
    protected bool     $softDelete = false;

    /**
     * عند true: كل find/all/where/count تُضيف
     * AND institution_id = <current_tenant> تلقائياً.
     * المودل المشتق يضبط هذا على true للـ tables متعددة المستأجرين.
     */
    protected bool $tenanted = false;

    public function __construct() {
        $this->db = Database::getInstance();
    }

    // ─── Tenant helpers ───────────────────────────────

    /**
     * يُعيد institution_id الحالي من الـ session أو null.
     * إذا كان الـ role هو OWNER أو ADMIN: لا قيد tenant.
     */
    protected function tenantId(): ?int {
        if (!$this->tenanted) return null;
        // PHASE 2 FIX: مركزة عبر TenantContext بدلاً من قراءة SESSION مباشرة
        return TenantContext::id();
    }

    /**
     * يُعيد fragment SQL للـ tenant scope — يستخدم ? placeholder دائماً.
     * $prefix = 'WHERE' | 'AND' حسب السياق.
     *
     * ⚠️ SECURITY FIX (SEC-001): لا تضمّ tenantId() مباشرةً في SQL.
     *    استخدم دائماً tenantBindings() لإضافة القيمة كـ parameter.
     */
    protected function tenantClause(string $prefix = 'AND'): string {
        return ($this->tenanted && $this->tenantId() !== null)
            ? " {$prefix} institution_id = ?"
            : '';
    }

    /**
     * يُعيد قيمة الـ tenant لتمريرها كـ parameter بعد tenantClause().
     * مثال الاستخدام:
     *   $sql    = "SELECT * FROM {$this->table} WHERE id=?" . $this->tenantClause();
     *   $types  = 'i' . $this->tenantTypeChar();
     *   $params = [$id, ...$this->tenantBindings()];
     */
    protected function tenantBindings(): array {
        if ($this->tenanted && $this->tenantId() !== null) {
            return [$this->tenantId()];
        }
        return [];
    }

    protected function tenantTypeChar(): string {
        return ($this->tenanted && $this->tenantId() !== null) ? 'i' : '';
    }

    /**
     * دالة المساعدة القديمة — محدَّثة لتستخدم Bindings بدلاً من Inline.
     */
    protected function tenantParams(array $types, array $vals): array {
        if ($this->tenanted && $this->tenantId() !== null) {
            return [
                'types' => $types[0] . 'i',
                'vals'  => array_merge($vals, [$this->tenantId()]),
            ];
        }
        return ['types' => $types[0], 'vals' => $vals];
    }

    // ─── CRUD ─────────────────────────────────────────

    public function find(int $id): ?array {
        $soft   = $this->softDelete ? ' AND deleted_at IS NULL' : '';
        $tenant = $this->tenantClause('AND');
        return $this->db->fetchOne(
            "SELECT * FROM {$this->table} WHERE {$this->pk}=?{$soft}{$tenant} LIMIT 1",
            'i' . $this->tenantTypeChar(), $id, ...$this->tenantBindings()
        );
    }

    /**
     * @param string $orderBy — trusted internal value only, never raw user input.
     */
    public function all(string $orderBy = '', int $limit = 0): array {
        $soft    = $this->softDelete ? ' AND deleted_at IS NULL' : '';
        $tenant  = $this->tenantClause('AND');
        $where   = ($soft || $tenant) ? ' WHERE 1=1' . $soft . $tenant : '';
        $order   = $orderBy ? " ORDER BY $orderBy" : '';
        $lim     = $limit   ? " LIMIT $limit"      : '';
        $tBinds  = $this->tenantBindings();
        $tTypes  = $this->tenantTypeChar();
        if ($tBinds) {
            return $this->db->fetchAll(
                "SELECT * FROM {$this->table}{$where}{$order}{$lim}",
                $tTypes, ...$tBinds
            );
        }
        return $this->db->fetchAll("SELECT * FROM {$this->table}{$where}{$order}{$lim}");
    }

    public function where(string $col, mixed $val, string $type = 's'): array {
        $soft   = $this->softDelete ? ' AND deleted_at IS NULL' : '';
        $tenant = $this->tenantClause('AND');
        return $this->db->fetchAll(
            "SELECT * FROM {$this->table} WHERE {$col}=?{$soft}{$tenant}",
            $type . $this->tenantTypeChar(), $val, ...$this->tenantBindings()
        );
    }

    public function count(string $where = '', string $types = '', mixed ...$params): int {
        $soft   = $this->softDelete ? ' AND deleted_at IS NULL' : '';
        $tenant = $this->tenantClause('AND');
        $clause = $where ? " WHERE {$where}{$soft}{$tenant}" : " WHERE 1=1{$soft}{$tenant}";
        if (!$where && !$soft && !$tenant) $clause = '';
        // أضف tenant binding إن وُجد
        $allTypes  = $types . $this->tenantTypeChar();
        $allParams = array_merge($params, $this->tenantBindings());
        return $this->db->count(
            "SELECT COUNT(*) c FROM {$this->table}{$clause}",
            $allTypes, ...$allParams
        );
    }

    /**
     * INSERT — uses RETURNING {pk} for reliable lastInsertId() in PostgreSQL.
     * عند $tenanted=true: يُضيف institution_id تلقائياً إذا لم يكن موجوداً.
     */
    public function create(array $data): int|false {
        // Tenant auto-inject
        if ($this->tenanted) {
            $tenantId = $this->tenantId();
            if ($tenantId !== null) {
                if (isset($data['institution_id']) && (int)$data['institution_id'] !== $tenantId) {
                    throw new \RuntimeException('Cannot create a record for another institution');
                }
                $data['institution_id'] = $tenantId;
            }
        }

        $cols         = implode(', ', array_keys($data));
        $placeholders = implode(', ', array_fill(0, count($data), '?'));
        $types        = $this->inferTypes(array_values($data));

        $stmt = $this->db->query(
            "INSERT INTO {$this->table} ({$cols}) VALUES ({$placeholders}) RETURNING {$this->pk}",
            $types, ...array_values($data)
        );
        if (!$stmt) return false;

        $row = $stmt->fetch();
        return $row ? (int)$row[$this->pk] : false;
    }

    public function update(int $id, array $data): bool {
        $setParts = [];
        $values   = [];
        $types    = '';

        foreach ($data as $col => $val) {
            if ($this->tenanted && $col === 'institution_id') {
                throw new \InvalidArgumentException('institution_id cannot be changed after record creation');
            }
            if (is_bool($val)) {
                $setParts[] = "{$col}=" . ($val ? 'TRUE' : 'FALSE');
            } else {
                $setParts[] = "{$col}=?";
                $values[]   = $val;
                $types     .= match(true) {
                    is_int($val)   => 'i',
                    is_float($val) => 'd',
                    default        => 's',
                };
            }
        }

        // Tenant guard: يتأكد أن الـ record ينتمي للـ tenant الحالي
        $tenantGuard = '';
        if ($this->tenanted && $this->tenantId() !== null) {
            $tenantGuard = ' AND institution_id = ?';
            $values[]    = $this->tenantId();
            $types      .= 'i';
        }

        $values[] = $id;
        $types   .= 'i';

        $result = $this->db->query(
            "UPDATE {$this->table} SET " . implode(', ', $setParts)
            . " WHERE {$this->pk}=?{$tenantGuard}",
            $types, ...$values
        );
        return $result !== false;
    }

    public function delete(int $id): bool {
        if ($this->softDelete) {
            return $this->update($id, ['deleted_at' => date('Y-m-d H:i:s')]);
        }

        $tenantGuard = '';
        $params      = [$id];
        $types       = 'i';

        if ($this->tenanted && $this->tenantId() !== null) {
            $tenantGuard = ' AND institution_id = ?';
            $params[]    = $this->tenantId();
            $types      .= 'i';
        }

        $result = $this->db->query(
            "DELETE FROM {$this->table} WHERE {$this->pk}=?{$tenantGuard}",
            $types, ...$params
        );
        return $result !== false;
    }

    // ─── Helper ───────────────────────────────────────

    protected function inferTypes(array $values): string {
        return implode('', array_map(fn($v) => match(true) {
            is_int($v)   => 'i',
            is_float($v) => 'd',
            is_bool($v)  => 'b',
            default      => 's',
        }, $values));
    }
}
