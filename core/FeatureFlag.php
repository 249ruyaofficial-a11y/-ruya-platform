<?php
// =====================================================
// core/FeatureFlag.php — Feature Flag Engine
// namespace Ruya\Core
//
// الاستخدام:
//   FeatureFlag::can('reports.advanced')          → bool
//   FeatureFlag::limit('students.max')             → int|null (null=unlimited)
//   FeatureFlag::check('courses.max', $count)      → bool (هل تجاوز الحد؟)
//   FeatureFlag::require('api.access')             → يوقف التنفيذ إذا لم يتاح
// =====================================================
namespace Ruya\Core;

class FeatureFlag
{
    /** Cache بسيط لـ request واحد — يمنع queries متكررة */
    private static array $_cache = [];

    // ─── Public API ───────────────────────────────────

    /**
     * هل الـ feature متاحة للمؤسسة الحالية؟
     */
    public static function can(string $feature): bool
    {
        $plan = self::currentPlan();
        if (!$plan) return false;
        return self::planHasFeature($plan, $feature);
    }

    /**
     * الحد الأقصى للـ feature (null = غير محدود).
     * مثال: FeatureFlag::limit('students.max') → 100
     */
    public static function limit(string $feature): ?int
    {
        $plan = self::currentPlan();
        if (!$plan) return 0;
        return self::planLimit($plan, $feature);
    }

    /**
     * تحقق أن القيمة الحالية لم تتجاوز الحد المسموح.
     * مثال: FeatureFlag::check('courses.max', $courseCount)
     */
    public static function check(string $feature, int $currentCount): bool
    {
        $limit = self::limit($feature);
        if ($limit === null) return true;  // unlimited
        return $currentCount < $limit;
    }

    /**
     * يُوقف التنفيذ برسالة خطأ إذا لم تتوفر الـ feature.
     * للاستخدام في API endpoints.
     */
    public static function require(string $feature, string $message = ''): void
    {
        if (!self::can($feature)) {
            $msg = $message ?: "هذه الميزة غير متاحة في خطتك الحالية ({$feature})";
            ApiResponse::forbidden($msg, 'FEATURE_NOT_AVAILABLE');
        }
    }

    /**
     * هل المؤسسة في grace period (الاشتراك انتهى لكن لم يُجمَّد بعد)؟
     */
    public static function inGracePeriod(?int $institutionId = null): bool
    {
        $instId = $institutionId ?? self::currentInstitutionId();
        if (!$instId) return false;

        $cacheKey = "grace_{$instId}";
        if (isset(self::$_cache[$cacheKey])) return self::$_cache[$cacheKey];

        $db  = Database::getInstance();
        $row = $db->fetchOne(
            "SELECT grace_ends_at FROM subscription_grace_periods
             WHERE institution_id = ? AND grace_ends_at > NOW()",
            'i', $instId
        );

        return self::$_cache[$cacheKey] = ($row !== null);
    }

    // ─── Internal ─────────────────────────────────────

    private static function currentPlan(): ?string
    {
        $instId = self::currentInstitutionId();
        if (!$instId) return null;

        $cacheKey = "plan_{$instId}";
        if (isset(self::$_cache[$cacheKey])) return self::$_cache[$cacheKey];

        $db   = Database::getInstance();
        $row  = $db->fetchOne(
            "SELECT subscription_plan, subscription_expires_at
             FROM institutions WHERE institution_id = ? AND is_active = TRUE",
            'i', $instId
        );

        if (!$row) return self::$_cache[$cacheKey] = null;

        // تحقق صلاحية الاشتراك
        if ($row['subscription_expires_at']) {
            $expired = strtotime($row['subscription_expires_at']) < time();
            if ($expired && !self::inGracePeriod($instId)) {
                // الاشتراك منتهٍ وخارج الـ grace period
                return self::$_cache[$cacheKey] = null;
            }
        }

        return self::$_cache[$cacheKey] = ($row['subscription_plan'] ?? 'basic');
    }

    private static function planHasFeature(string $plan, string $feature): bool
    {
        $cacheKey = "feat_{$plan}_{$feature}";
        if (isset(self::$_cache[$cacheKey])) return self::$_cache[$cacheKey];

        $db  = Database::getInstance();
        $row = $db->fetchOne(
            "SELECT limit_value FROM plan_features
             WHERE plan_name = ? AND feature_key = ?",
            'ss', $plan, $feature
        );

        return self::$_cache[$cacheKey] = ($row !== null);
    }

    private static function planLimit(string $plan, string $feature): ?int
    {
        $cacheKey = "limit_{$plan}_{$feature}";
        if (isset(self::$_cache[$cacheKey])) return self::$_cache[$cacheKey];

        $db  = Database::getInstance();
        $row = $db->fetchOne(
            "SELECT limit_value FROM plan_features
             WHERE plan_name = ? AND feature_key = ?",
            'ss', $plan, $feature
        );

        if (!$row) return self::$_cache[$cacheKey] = 0;
        return self::$_cache[$cacheKey] = $row['limit_value']; // null = unlimited
    }

    private static function currentInstitutionId(): ?int
    {
        $id = (int)($_SESSION['institution_id'] ?? 0);
        return $id > 0 ? $id : null;
    }

    /** تفريغ الـ cache (مفيد في tests) */
    public static function clearCache(): void
    {
        self::$_cache = [];
    }
}
