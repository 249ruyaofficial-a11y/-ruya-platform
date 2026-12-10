<?php
// =====================================================
// app/Services/AuditService.php
// النقطة الوحيدة لتسجيل كل العمليات الحساسة
//
// الاستخدام:
//   AuditService::log('user.create', 'users', $userId, null, $newData);
//   AuditService::log('grade.edit', 'grades', $gradeId, $old, $new, 'warning');
//   AuditService::login($userId);
//   AuditService::logout($userId);
// =====================================================
namespace Ruya\App\Services;

use Ruya\Tenant\TenantContext;

use Ruya\App\Repositories\AuditRepository;
use Ruya\Core\Logger;

class AuditService
{
    private static ?AuditRepository $repo = null;

    /** Actions المُصنَّفة كـ warning تلقائياً */
    private const WARNING_ACTIONS = [
        'user.delete', 'user.toggle_active', 'user.change_role',
        'grade.edit', 'grade.delete',
        'receipt.approve', 'receipt.reject',
        'permission.grant', 'permission.revoke',
        'institution.delete',
    ];

    /** Actions المُصنَّفة كـ critical تلقائياً */
    private const CRITICAL_ACTIONS = [
        'login.failed', 'login.blocked',
        'system.settings.edit',
        'user.force_logout',
        'rbac.role.delete',
        'data.export',
    ];

    // ── الدالة الرئيسية ───────────────────────────────

    public static function log(
        string  $action,
        ?string $entityType = null,
        ?int    $entityId   = null,
        mixed   $oldData    = null,
        mixed   $newData    = null,
        ?string $severity   = null
    ): void {
        try {
            $severity ??= self::resolveSeverity($action);

            self::repo()->insert([
                'user_id'        => (int)($_SESSION['user_id'] ?? 0) ?: null,
                'action'         => $action,
                'entity_type'    => $entityType,
                'entity_id'      => $entityId,
                'old_data'       => self::sanitize($oldData),
                'new_data'       => self::sanitize($newData),
                'ip_address'     => self::ip(),
                'user_agent'     => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 300),
                'institution_id' => TenantContext::id(), // PHASE 9: مركزي عبر TenantContext
                'severity'       => $severity,
            ]);
        } catch (\Throwable $e) {
            // لا نوقف التنفيذ إذا فشل الـ audit
            Logger::error('AuditService failed', ['err' => $e->getMessage()]);
        }
    }

    // ── Auth Events ───────────────────────────────────

    public static function login(int $userId, bool $success = true): void
    {
        self::logAs($userId, $success ? 'login.success' : 'login.failed',
            severity: $success ? 'info' : 'critical');
    }

    public static function logout(int $userId): void
    {
        self::logAs($userId, 'logout');
    }

    public static function loginBlocked(string $identifier): void
    {
        self::log('login.blocked', 'auth', null,
            null, ['identifier' => $identifier], 'critical');
    }

    // ── Entity shortcuts ──────────────────────────────

    public static function created(string $entity, int $id, array $data): void
    {
        self::log("{$entity}.create", $entity, $id, null, $data);
    }

    public static function updated(string $entity, int $id, array $old, array $new): void
    {
        // سجّل فقط الحقول التي تغيرت
        $diff = array_diff_assoc($new, $old);
        if (empty($diff)) return;
        self::log("{$entity}.edit", $entity, $id, $old, $diff);
    }

    public static function deleted(string $entity, int $id, array $data): void
    {
        self::log("{$entity}.delete", $entity, $id, $data, null, 'warning');
    }

    public static function permissionGranted(int $roleId, string $permission, int $grantedBy): void
    {
        self::logAs($grantedBy, 'permission.grant', 'rbac_roles', $roleId,
            null, ['permission' => $permission], 'warning');
    }

    public static function permissionRevoked(int $roleId, string $permission, int $revokedBy): void
    {
        self::logAs($revokedBy, 'permission.revoke', 'rbac_roles', $roleId,
            null, ['permission' => $permission], 'warning');
    }

    // ── Query ─────────────────────────────────────────

    public static function query(array $filters = [], int $page = 1, int $perPage = 50): array
    {
        $offset = ($page - 1) * $perPage;
        $total  = self::repo()->count($filters);
        $rows   = self::repo()->query($filters, $perPage, $offset);
        return compact('rows', 'total', 'page', 'perPage');
    }

    // ── Internals ─────────────────────────────────────

    private static function logAs(
        int $userId, string $action,
        ?string $entityType = null, ?int $entityId = null,
        mixed $oldData = null, mixed $newData = null,
        string $severity = 'info'
    ): void {
        try {
            self::repo()->insert([
                'user_id'        => $userId,
                'action'         => $action,
                'entity_type'    => $entityType,
                'entity_id'      => $entityId,
                'old_data'       => self::sanitize($oldData),
                'new_data'       => self::sanitize($newData),
                'ip_address'     => self::ip(),
                'user_agent'     => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 300),
                'institution_id' => TenantContext::id(), // PHASE 9: مركزي عبر TenantContext
                'severity'       => $severity,
            ]);
        } catch (\Throwable $e) {
            Logger::error('AuditService::logAs failed', ['err' => $e->getMessage()]);
        }
    }

    private static function resolveSeverity(string $action): string
    {
        if (in_array($action, self::CRITICAL_ACTIONS, true)) return 'critical';
        if (in_array($action, self::WARNING_ACTIONS, true))  return 'warning';
        return 'info';
    }

    /** يُزيل الحقول الحساسة (passwords, tokens) قبل التخزين */
    private static function sanitize(mixed $data): ?array
    {
        if ($data === null) return null;
        if (!is_array($data)) return ['value' => $data];

        $sensitive = ['password', 'token', 'secret', 'api_key', 'hash'];
        return array_diff_key($data,
            array_flip(array_filter(array_keys($data),
                fn($k) => in_array(strtolower($k), $sensitive, true)
            ))
        );
    }

    private static function ip(): ?string
    {
        return $_SERVER['HTTP_X_FORWARDED_FOR']
            ?? $_SERVER['HTTP_X_REAL_IP']
            ?? $_SERVER['REMOTE_ADDR']
            ?? null;
    }

    private static function repo(): AuditRepository
    {
        return self::$repo ??= new AuditRepository();
    }
}
