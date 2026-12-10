<?php
namespace Ruya\App\Repositories;

use Ruya\Core\Database;
use Ruya\App\Contracts\NotificationRepositoryInterface;

class NotificationRepository implements NotificationRepositoryInterface
{
    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    public function insert(array $data): int|false
    {
        $stmt = $this->db->query(
            "INSERT INTO notifications
                (user_id, title, body, type, link, priority, expires_at,
                 action_label, action_url, meta)
             VALUES (?,?,?,?,?,?,?,?,?,?::jsonb)
             RETURNING notification_id",
            'issssissss',
            $data['user_id'],
            $data['title'],
            $data['body']         ?? null,
            $data['type']         ?? 'info',
            $data['link']         ?? null,
            $data['priority']     ?? 0,
            $data['expires_at']   ?? null,
            $data['action_label'] ?? null,
            $data['action_url']   ?? null,
            isset($data['meta']) ? json_encode($data['meta'], JSON_UNESCAPED_UNICODE) : null
        );
        $row = $stmt ? $stmt->fetch() : null;
        return $row ? (int)$row['notification_id'] : false;
    }

    public function findForUser(
        int $userId,
        bool $unreadOnly    = false,
        bool $includeArchived = false,
        int  $limit         = 20,
        int  $offset        = 0
    ): array {
        $where  = ['n.user_id = ?'];
        $types  = 'i';
        $params = [$userId];

        if ($unreadOnly)       $where[] = 'n.is_read = FALSE';
        if (!$includeArchived) $where[] = 'n.archived_at IS NULL';

        $whereSQL = 'WHERE ' . implode(' AND ', $where);
        return $this->db->fetchAll(
            "SELECT notification_id, title, body, type, link,
                    is_read, priority, created_at, read_at, archived_at,
                    action_label, action_url, meta
             FROM notifications n
             $whereSQL
             ORDER BY n.priority DESC, n.created_at DESC
             LIMIT ? OFFSET ?",
            $types . 'ii', ...array_merge($params, [$limit, $offset])
        );
    }

    public function countForUser(int $userId, bool $unreadOnly = false): int
    {
        $extra = $unreadOnly ? ' AND is_read = FALSE' : '';
        return $this->db->count(
            "SELECT COUNT(*) FROM notifications
             WHERE user_id = ? AND archived_at IS NULL{$extra}",
            'i', $userId
        );
    }

    public function markRead(int $notifId, int $userId): bool
    {
        return $this->db->query(
            "UPDATE notifications SET is_read=TRUE, read_at=NOW()
             WHERE notification_id=? AND user_id=? AND is_read=FALSE",
            'ii', $notifId, $userId
        ) !== false;
    }

    public function markAllRead(int $userId): int
    {
        $stmt = $this->db->query(
            "UPDATE notifications SET is_read=TRUE, read_at=NOW()
             WHERE user_id=? AND is_read=FALSE AND archived_at IS NULL
             RETURNING notification_id",
            'i', $userId
        );
        return $stmt ? $stmt->rowCount() : 0;
    }

    public function archive(int $notifId, int $userId): bool
    {
        return $this->db->query(
            "UPDATE notifications SET archived_at=NOW()
             WHERE notification_id=? AND user_id=?",
            'ii', $notifId, $userId
        ) !== false;
    }

    public function archiveAllRead(int $userId): int
    {
        $stmt = $this->db->query(
            "UPDATE notifications SET archived_at=NOW()
             WHERE user_id=? AND is_read=TRUE AND archived_at IS NULL",
            'i', $userId
        );
        return $stmt ? $stmt->rowCount() : 0;
    }

    public function delete(int $notifId, int $userId): bool
    {
        return $this->db->query(
            "DELETE FROM notifications WHERE notification_id=? AND user_id=?",
            'ii', $notifId, $userId
        ) !== false;
    }

    /** Broadcast: إرسال لكل مستخدمي role أو institution */
    public function bulkInsert(array $rows): int
    {
        if (empty($rows)) return 0;
        $count = 0;
        foreach ($rows as $row) {
            if ($this->insert($row)) $count++;
        }
        return $count;
    }

    public function getUsersForBroadcast(?int $institutionId, ?int $roleId): array
    {
        $where  = ['is_active = TRUE', 'deleted_at IS NULL'];
        $types  = '';
        $params = [];

        if ($institutionId) {
            $where[]  = 'user_id IN (SELECT user_id FROM institution_users WHERE institution_id=?)';
            $types   .= 'i';
            $params[] = $institutionId;
        }
        if ($roleId) {
            $where[]  = 'role_id = ?';
            $types   .= 'i';
            $params[] = $roleId;
        }

        return $this->db->fetchAll(
            'SELECT user_id FROM users WHERE ' . implode(' AND ', $where),
            $types, ...$params
        );
    }
}
