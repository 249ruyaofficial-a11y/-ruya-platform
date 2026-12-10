<?php
namespace Ruya\Mail\Jobs;

use Ruya\Tenant\TenantContext;

/**
 * BroadcastNotificationJob
 * يُرسل إشعار جماعي بـ INSERT batch بدلاً من loop
 * يُشغَّل من Queue Worker — لا يحجب الـ request
 */
class BroadcastNotificationJob
{
    private const BATCH_SIZE = 500; // INSERT batch size

    public function handle(array $payload, \Database $db): void
    {
        $title        = $payload['title']         ?? '';
        $body         = $payload['body']          ?? '';
        $type         = $payload['type']          ?? 'system';
        $institutionId = $payload['institutionId'] ?? null;
        $roleId        = $payload['roleId']        ?? null;
        $currentTenantId = TenantContext::id();
        if ($currentTenantId !== null) {
            if ($institutionId !== null && (int)$institutionId !== $currentTenantId) {
                throw new \RuntimeException('Broadcast tenant does not match worker tenant context');
            }
            $institutionId = $currentTenantId;
        }

        // Build target user IDs
        $sql    = "SELECT u.user_id FROM users u";
        $params = [];
        $types  = '';
        $where  = ['u.is_active = TRUE', 'u.deleted_at IS NULL'];

        if ($institutionId !== null) {
            $sql    .= " JOIN institution_users iu ON u.user_id = iu.user_id";
            $where[]  = "iu.institution_id = ?";
            $params[] = (int)$institutionId;
            $types   .= 'i';
        }
        if ($roleId !== null) {
            $where[]  = "u.role_id = ?";
            $params[] = (int)$roleId;
            $types   .= 'i';
        }

        $sql .= ' WHERE ' . implode(' AND ', $where);
        $users = $db->fetchAll($sql, $types, ...$params);

        if (empty($users)) return;

        // Batch INSERT
        $ids    = array_column($users, 'user_id');
        $chunks = array_chunk($ids, self::BATCH_SIZE);

        foreach ($chunks as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '(?,?,?,?,NOW())'));
            $batchTypes   = str_repeat('isssi', count($chunk));
            $batchParams  = [];

            foreach ($chunk as $uid) {
                $batchParams[] = (int)$uid;
                $batchParams[] = $title;
                $batchParams[] = $body;
                $batchParams[] = $type;
                $batchParams[] = ''; // link empty for broadcasts
            }

            $db->query(
                "INSERT INTO notifications (user_id, title, body, type, link, created_at)
                 VALUES {$placeholders}
                 ON CONFLICT DO NOTHING",
                $batchTypes,
                ...$batchParams
            );
        }

        // Invalidate cache for all affected users (bulk)
        if (class_exists('Ruya\\Cache\\CacheManager')) {
            $cache = \Ruya\Cache\CacheManager::getInstance();
            foreach ($ids as $uid) {
                $cache->forget("notif_count:{$uid}");
            }
        }

        \Logger::info('Broadcast sent', [
            'recipients' => count($ids),
            'type'       => $type,
            'title'      => mb_substr($title, 0, 50),
        ]);
    }
}
