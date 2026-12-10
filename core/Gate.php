<?php
namespace Ruya\Core;

use Ruya\Tenant\TenantContext;

// =====================================================
// core/Gate.php — واجهة التحقق من الصلاحيات
// =====================================================

class Gate {

    /**
     * هل المستخدم الحالي يملك الصلاحية؟
     */
    public static function can(string $permission): bool {
        $roleId = $_SESSION['role_id'] ?? 0;
        return Permissions::roleHas($roleId, $permission);
    }

    /**
     * Tenant Isolation — هل المورد ينتمي لمؤسسة المستخدم الحالي؟
     * يُستخدم في institution controllers
     */
    public static function ownedByInstitution(int $resourceInstId): bool {
        // Admin و Owner يرون كل شيء
        if (self::hasRole(ROLE_OWNER, ROLE_ADMIN)) return true;
        if ($resourceInstId <= 0) return false;
        try {
            return TenantContext::require() === $resourceInstId;
        } catch (\RuntimeException) {
            return false;
        }
    }

    public static function requireInstitutionOwnership(int $resourceInstId): void {
        if (!self::ownedByInstitution($resourceInstId)) {
            http_response_code(403);
            include __DIR__ . '/../views/403.php';
            exit;
        }
    }

    /**
     * لـ API — تحقق من Tenant
     */
    /**
     * v18 CRITICAL FIX: كانت هذه الدالة معرَّفة مرتين حرفياً بنفس التوقيع
     * في نفس الكلاس — خطأ PHP فادح (Cannot redeclare) يمنع تحميل الملف
     * بالكامل، أي كل طلب يمر عبر Gate (كل المنصة تقريباً) كان سيفشل بـ 500.
     * أُزيلت النسخة الأولى هنا؛ أُبقي على الثانية (أسفل الملف) لأنها أكثر
     * اتساقاً مع نمط استجابة الأخطاء JSON في authorizeApi().
     */

    /**
     * هل المستخدم لا يملك الصلاحية؟
     */
    public static function cannot(string $permission): bool {
        return !self::can($permission);
    }

    /**
     * أوقف التنفيذ إذا لم تكن لديه الصلاحية (يُستخدم في Controllers)
     */
    public static function authorize(string $permission): void {
        if (!self::can($permission)) {
            http_response_code(403);
            include __DIR__ . '/../views/403.php';
            exit;
        }
    }

    /**
     * تحقق من ملكية مورد (هل user_id يساوي owner_id أو لديه override؟)
     * مثال: هل الأستاذ يملك الكورس، أو هو أدمن؟
     */
    public static function owns(int $ownerId, string $overridePermission = ''): bool {
        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId === $ownerId) return true;
        if ($overridePermission && self::can($overridePermission)) return true;
        return false;
    }

    /**
     * تحقق من ملكية أو رفض
     */
    public static function authorizeOwnership(int $ownerId, string $overridePermission = ''): void {
        if (!self::owns($ownerId, $overridePermission)) {
            http_response_code(403);
            include __DIR__ . '/../views/403.php';
            exit;
        }
    }

    /**
     * هل المستخدم له أحد هذه الأدوار؟
     */
    public static function hasRole(int ...$roles): bool {
        return in_array($_SESSION['role_id'] ?? 0, $roles);
    }

    /**
     * أوقف التنفيذ إذا لم يكن له أحد هذه الأدوار
     */
    public static function requireRole(int ...$roles): void {
        if (!self::hasRole(...$roles)) {
            http_response_code(403);
            include __DIR__ . '/../views/403.php';
            exit;
        }
    }

    /**
     * للاستخدام في الـ View — يعيد string فارغ إذا لم تكن لديه صلاحية
     * مثال: <?= Gate::when('users.delete', '<button>حذف</button>') ?>
     */
    public static function when(string $permission, string $html): string {
        return self::can($permission) ? $html : '';
    }

    /**
     * لـ JSON API — يُعيد 403 JSON موحد عبر ApiResponse
     */
    public static function authorizeApi(string $permission): void {
        if (!self::can($permission)) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            $body = [
                'success' => false,
                'code'    => 403,
                'error'   => 'غير مصرح — صلاحية مطلوبة: ' . $permission,
                'meta'    => ['timestamp' => gmdate('c'), 'version' => 'v1'],
            ];
            echo json_encode($body, JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    /**
     * Tenant API authorize — تحقق من permission + institution ownership
     */
    public static function authorizeApiTenant(string $permission, int $resourceInstId): void {
        self::authorizeApi($permission);
        if (!self::ownedByInstitution($resourceInstId)) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false, 'code' => 403,
                'error'   => 'لا يمكنك الوصول لموارد مؤسسة أخرى',
                'meta'    => ['timestamp' => gmdate('c'), 'version' => 'v1'],
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
}
