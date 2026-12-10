<?php
// =====================================================
// src/Tenant/TenantContext.php
// PHASE 2 — Multi-Layer Tenant Isolation
//
// طبقة مركزية واحدة لكل عمليات Tenant Isolation.
// تُستخدم من: Models, Services, Jobs, APIs, Exports
//
// الاستخدام:
//   TenantContext::id()        → institution_id أو null
//   TenantContext::require()   → يرمي exception إذا لا يوجد context
//   TenantContext::addScope()  → يُضيف institution_id = ? لـ query
//   TenantContext::forJob()    → يُعيد payload مع institution_id مضمون
// =====================================================
namespace Ruya\Tenant;

use Ruya\Core\Logger;

final class TenantContext
{
    /** Override للـ CLI / system processes */
    private static ?int $forcedId = null;
    private static bool $bypassed = false;

    /**
     * institution_id الحالي من الـ session.
     * يُعيد null فقط لمالك/مدير منصة مصادق عليه أو سياق system bypass صريح.
     */
    public static function id(): ?int
    {
        if (self::$bypassed) return null;
        if (self::$forcedId !== null) return self::$forcedId;

        $roleId = (int)($_SESSION['role_id'] ?? 0);

        // Only authenticated platform Owner/Admin may operate without tenant scope.
        if (!empty($_SESSION['user_id']) && defined('ROLE_OWNER') && defined('ROLE_ADMIN')
            && in_array($roleId, [ROLE_OWNER, ROLE_ADMIN], true)) {
            return null;
        }

        $tid = (int)($_SESSION['institution_id'] ?? 0);
        if ($tid > 0 && !empty($_SESSION['user_id'])) return $tid;

        // No implicit CLI/anonymous bypass: callers must explicitly establish a
        // tenant with force()/as() or an audited system context with bypass().
        throw new \RuntimeException('Tenant context missing; refusing unscoped access');
    }

    /**
     * يُعيد institution_id أو يرمي exception.
     * للاستخدام في السياقات التي تتطلب tenant إلزامياً.
     */
    public static function require(): int
    {
        $id = self::id();
        if ($id === null) {
            throw new \RuntimeException('Tenant context مطلوب — لا يوجد institution_id في الـ session');
        }
        return $id;
    }

    /**
     * هل المستخدم الحالي غير مقيّد بـ tenant (Owner/Admin أو system bypass صريح)?
     */
    public static function isUnrestricted(): bool
    {
        return self::id() === null;
    }

    /**
     * يُضيف tenant scope لاستعلام SQL.
     *
     * @param string   $column  اسم العمود (مثل 'institution_id' أو 'c.institution_id')
     * @param string[] &$where  مصفوفة WHERE clauses تُضاف إليها
     * @param array    &$params params تُضاف إليها
     * @param string   &$types  type string تُضاف إليه
     * @return bool true إذا أُضيف scope
     */
    public static function addScope(
        array  &$where,
        array  &$params,
        string &$types,
        string $column = 'institution_id'
    ): bool {
        $tid = self::id();
        if ($tid === null) return false; // Owner/Admin: بلا قيد

        // Column validation — منع injection
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/', $column)) {
            throw new \InvalidArgumentException("اسم عمود Tenant غير صالح: {$column}");
        }

        $where[]  = "{$column} = ?";
        $params[] = $tid;
        $types   .= 'i';
        return true;
    }

    /**
     * بناء WHERE clause مباشر للاستخدام في SQL.
     * مثال: WHERE institution_id = ? AND ...
     */
    public static function sqlClause(string $column = 'institution_id', string $prefix = 'AND'): array
    {
        $tid = self::id();
        if ($tid === null) return ['sql' => '', 'params' => [], 'types' => ''];

        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/', $column)) {
            throw new \InvalidArgumentException("اسم عمود غير صالح: {$column}");
        }

        $prefix = in_array(strtoupper($prefix), ['AND', 'WHERE'], true) ? strtoupper($prefix) : 'AND';

        return [
            'sql'    => " {$prefix} {$column} = ?",
            'params' => [$tid],
            'types'  => 'i',
        ];
    }

    /**
     * التحقق من أن resource ينتمي للـ tenant الحالي.
     * يسجّل محاولة اختراق ويرمي exception عند انتهاك.
     *
     * @param int    $resourceInstId  institution_id من قاعدة البيانات
     * @param string $context         لـ audit log
     */
    public static function assertOwns(int $resourceInstId, string $context = ''): void
    {
        $tid = self::id();
        if ($tid === null) return; // Owner/Admin يرون كل شيء

        if ($resourceInstId <= 0 || $resourceInstId !== $tid) {
            Logger::security('TENANT_ESCAPE_ATTEMPT', [
                'session_inst'  => $tid,
                'resource_inst' => $resourceInstId,
                'user_id'       => $_SESSION['user_id'] ?? null,
                'context'       => $context,
                'uri'           => $_SERVER['REQUEST_URI'] ?? '',
            ]);
            throw new \RuntimeException("Tenant isolation violation: {$context}");
        }
    }

    /**
     * يُضيف institution_id لـ Job payload تلقائياً.
     * يُستخدم عند dispatch أي Job.
     *
     * @param array $payload  payload الأصلي
     * @return array payload مع institution_id مضمون
     */
    public static function forJob(array $payload): array
    {
        $tid = self::id();
        if ($tid !== null) {
            if (isset($payload['institution_id']) && (int)$payload['institution_id'] !== $tid) {
                throw new \RuntimeException('Job tenant does not match current tenant context');
            }
            $payload['institution_id'] = $tid;
            unset($payload['_tenant_scope']);
            return $payload;
        }

        // Global jobs are explicit and can only be dispatched from a privileged
        // Owner/Admin session or an explicitly bypassed system context. Do not
        // allow an ambiguous tenant field to silently downgrade this marker.
        if (isset($payload['institution_id'])) {
            throw new \RuntimeException('Global job payload cannot contain institution_id; establish a tenant context explicitly');
        }
        $payload['_tenant_scope'] = 'global';
        return $payload;
    }

    /**
     * تعيين tenant يدوياً (للـ CLI و tests و background jobs).
     */
    public static function force(int $institutionId): void
    {
        if (php_sapi_name() !== 'cli') {
            throw new \RuntimeException('Tenant override is restricted to trusted CLI workers');
        }
        if ($institutionId <= 0) {
            throw new \InvalidArgumentException('institution_id يجب أن يكون موجباً');
        }
        self::$forcedId = $institutionId;
        self::$bypassed = false;
    }

    /**
     * تجاوز الـ tenant isolation (Owner/System context).
     * يجب استخدامها بحذر شديد — للـ CLI/admin فقط.
     */
    public static function bypass(): void
    {
        $roleId = (int)($_SESSION['role_id'] ?? 0);
        $isPlatformAdmin = !empty($_SESSION['user_id'])
            && defined('ROLE_OWNER') && defined('ROLE_ADMIN')
            && in_array($roleId, [ROLE_OWNER, ROLE_ADMIN], true);
        if (php_sapi_name() !== 'cli' && !$isPlatformAdmin) {
            throw new \RuntimeException('Tenant bypass is restricted to trusted system/admin contexts');
        }
        self::$bypassed = true;
        self::$forcedId = null;
    }

    /**
     * إعادة الضبط (للـ tests).
     */
    public static function reset(): void
    {
        self::$forcedId = null;
        self::$bypassed = false;
    }

    /**
     * تشغيل callback مع tenant context محدد.
     * يُعيد النتيجة ويُعيد الضبط بعد الانتهاء.
     */
    public static function as(int $institutionId, callable $callback): mixed
    {
        $prev   = self::$forcedId;
        $bypass = self::$bypassed;
        self::force($institutionId);
        try {
            return $callback();
        } finally {
            self::$forcedId = $prev;
            self::$bypassed = $bypass;
        }
    }

    /**
     * تشغيل callback بدون قيد tenant (للـ admin operations).
     */
    public static function withoutScope(callable $callback): mixed
    {
        $prev   = self::$forcedId;
        $bypass = self::$bypassed;
        self::bypass();
        try {
            return $callback();
        } finally {
            self::$forcedId = $prev;
            self::$bypassed = $bypass;
        }
    }
}
