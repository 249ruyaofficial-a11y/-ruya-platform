<?php
// =====================================================
// src/Http/AuditMiddleware.php
// يُسجّل تلقائياً العمليات الحساسة على API endpoints
// =====================================================
namespace Ruya\Http;

use Ruya\App\Services\AuditService;

class AuditMiddleware
{
    /** خريطة: [METHOD + pattern] → action name */
    private static array $map = [
        'POST:users'            => 'user.create',
        'PUT:users'             => 'user.edit',
        'PATCH:users'           => 'user.edit',
        'DELETE:users'          => 'user.delete',
        'POST:grades'           => 'grade.edit',
        'PUT:grades'            => 'grade.edit',
        'POST:receipts'         => 'receipt.create',
        'PUT:receipts'          => 'receipt.edit',
        'POST:auth/login'       => 'login.attempt',
        'DELETE:auth/logout'    => 'logout',
        'POST:rbac/roles'       => 'rbac.role.create',
        'POST:rbac'             => 'permission.grant',
        'DELETE:rbac'           => 'permission.revoke',
    ];

    /**
     * استدعه في نهاية API handlers التي تُعدّل بيانات حساسة.
     * يُسجّل تلقائياً بناءً على الـ endpoint والـ method.
     */
    public static function capture(
        string $endpoint,
        ?array $oldData = null,
        ?array $newData = null,
        ?int   $entityId = null
    ): void {
        $method  = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $key     = "{$method}:{$endpoint}";
        $action  = self::$map[$key] ?? "{$method}:{$endpoint}";

        // استخراج entity type من الـ endpoint
        $entity  = explode('/', trim($endpoint, '/'))[0];

        AuditService::log($action, $entity, $entityId, $oldData, $newData);
    }
}
