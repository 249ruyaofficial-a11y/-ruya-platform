<?php
namespace Ruya\App\Repositories;

use Ruya\Core\Database;
use Ruya\App\Contracts\AuditRepositoryInterface;
use Ruya\Tenant\TenantContext;

class AuditRepository implements AuditRepositoryInterface
{
    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    public function insert(array $data): bool
    {
        $result = $this->db->query(
            "INSERT INTO audit_logs
                (user_id, action, entity_type, entity_id,
                 old_data, new_data, ip_address, user_agent,
                 institution_id, severity)
             VALUES (?,?,?,?,?::jsonb,?::jsonb,?::inet,?,?,?)",
            'ississssis',
            $data['user_id'],
            $data['action'],
            $data['entity_type']    ?? null,
            $data['entity_id']      ?? null,
            $data['old_data']       ? json_encode($data['old_data'], JSON_UNESCAPED_UNICODE) : null,
            $data['new_data']       ? json_encode($data['new_data'], JSON_UNESCAPED_UNICODE) : null,
            $data['ip_address']     ?? null,
            $data['user_agent']     ?? null,
            $data['institution_id'] ?? null,
            $data['severity']       ?? 'info'
        );
        return $result !== false;
    }

    /**
     * v18: يبني شروط الفلترة — مستخدَمة من query() وcount() معاً حتى لا
     * تنحرف الدالتان عن بعض (كانت count() تتجاهل institution_id/entity_id/
     * from/to رغم أن query() تطبّقها). عزل المؤسسات مركزي هنا عبر
     * TenantContext بدل الاعتماد على كل استدعاء API ليتذكّر تطبيقه بنفسه.
     */
    private function buildFilterConditions(array $filters): array
    {
        $conditions = ['1=1'];
        $types      = '';
        $params     = [];

        $scoped = TenantContext::addScope($conditions, $params, $types, 'a.institution_id');
        if (!$scoped && !empty($filters['institution_id'])) {
            $conditions[] = 'a.institution_id = ?';
            $types .= 'i'; $params[] = (int)$filters['institution_id'];
        }

        if (!empty($filters['user_id'])) {
            $conditions[] = 'a.user_id = ?';
            $types .= 'i'; $params[] = $filters['user_id'];
        }
        if (!empty($filters['action'])) {
            $conditions[] = 'a.action = ?';
            $types .= 's'; $params[] = $filters['action'];
        }
        if (!empty($filters['entity_type'])) {
            $conditions[] = 'a.entity_type = ?';
            $types .= 's'; $params[] = $filters['entity_type'];
        }
        if (!empty($filters['entity_id'])) {
            $conditions[] = 'a.entity_id = ?';
            $types .= 'i'; $params[] = $filters['entity_id'];
        }
        if (!empty($filters['severity'])) {
            $conditions[] = 'a.severity = ?';
            $types .= 's'; $params[] = $filters['severity'];
        }
        if (!empty($filters['from'])) {
            $conditions[] = 'a.created_at >= ?';
            $types .= 's'; $params[] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $conditions[] = 'a.created_at <= ?';
            $types .= 's'; $params[] = $filters['to'];
        }

        return ['where' => implode(' AND ', $conditions), 'types' => $types, 'params' => $params];
    }

    public function query(array $filters = [], int $limit = 50, int $offset = 0): array
    {
        $f      = $this->buildFilterConditions($filters);
        $types  = $f['types'] . 'ii';
        $params = [...$f['params'], $limit, $offset];

        return $this->db->fetchAll(
            "SELECT a.*, u.username
             FROM audit_logs a
             LEFT JOIN users u ON u.user_id = a.user_id
             WHERE {$f['where']}
             ORDER BY a.created_at DESC
             LIMIT ? OFFSET ?",
            $types, ...$params
        );
    }

    public function count(array $filters = []): int
    {
        $f = $this->buildFilterConditions($filters);

        return $this->db->count(
            "SELECT COUNT(*) FROM audit_logs a WHERE {$f['where']}",
            $f['types'], ...$f['params']
        );
    }
}
