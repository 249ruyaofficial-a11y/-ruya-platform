<?php
namespace Ruya\Mail\Jobs;

use Ruya\Tenant\TenantContext;

/**
 * SendNotificationJob — إدراج إشعار واحد في DB
 * يُشغَّل من Queue Worker
 */
class SendNotificationJob
{
    public function handle(array $payload, \Database $db): void
    {
        $userId = (int)($payload['userId'] ?? $payload['user_id'] ?? 0);
        $title  = $payload['title']  ?? '';
        $body   = $payload['body']   ?? '';
        $type   = $payload['type']   ?? 'info';
        $link   = $payload['link']   ?? '';

        if (!$userId || !$title) return;

        $tenantId = TenantContext::id();
        if ($tenantId !== null) {
            $belongsToTenant = $db->fetchOne(
                'SELECT 1 FROM institution_users WHERE user_id=? AND institution_id=? LIMIT 1',
                'ii', $userId, $tenantId
            );
            if (!$belongsToTenant) {
                \Logger::security('CROSS_TENANT_NOTIFICATION_BLOCKED', [
                    'target_user_id' => $userId,
                    'tenant_id' => $tenantId,
                ]);
                throw new \RuntimeException('Notification target is outside the current tenant');
            }
        }

        $db->query(
            "INSERT INTO notifications (user_id, title, body, type, link, created_at)
             VALUES (?,?,?,?,?,NOW())
             ON CONFLICT DO NOTHING",
            'issss', $userId, $title, $body, $type, $link
        );

        // Invalidate unread count cache
        if (class_exists('Ruya\\Cache\\CacheManager')) {
            \Ruya\Cache\CacheManager::getInstance()->forget("notif_count:{$userId}");
        }
    }
}
