<?php
namespace Ruya\Core;

// =====================================================
// core/Permissions.php
// Facade للـ RBAC — يجمع بين DB وHardcoded كـ fallback
// Gate::can() يستدعي هذا الملف مباشرة — backward compat محفوظ
// =====================================================

class Permissions
{
    /**
     * Hardcoded fallback — يُستخدم إذا فشل DB
     * مُهيَّأ بـ lazy init في getFallback() لأن ROLE_* constants
     * تُعرَّف في config/app.php وقد لا تكون متاحة وقت تعريف الـ property
     */
    private static ?array $fallback = null;

    private static function getFallback(): array
    {
        if (self::$fallback !== null) return self::$fallback;

        self::$fallback = [
            ROLE_OWNER => [
                'system.settings','system.logs','system.roles',
                'users.view','users.create','users.edit','users.delete',
                'users.toggle_active','users.change_role',
                'institutions.view','institutions.create','institutions.edit','institutions.delete',
                'courses.view','courses.create','courses.edit','courses.delete','courses.publish',
                'grades.view','grades.edit',
                'attendance.view','attendance.edit',
                'receipts.view','receipts.approve','receipts.reject',
                'requests.view','requests.reply',
                'announcements.create','announcements.delete',
                'reports.view',
            ],
            ROLE_ADMIN => [
                'users.view','users.create','users.edit','users.toggle_active','users.change_role',
                'institutions.view',
                'courses.view','courses.edit','courses.publish',
                'grades.view','attendance.view',
                'receipts.view','receipts.approve','receipts.reject',
                'requests.view','requests.reply',
                'announcements.create','announcements.delete',
                'reports.view',
            ],
            ROLE_INSTITUTION => [
                'courses.view','courses.create','courses.edit','courses.publish',
                'users.view','grades.view','attendance.view',
                'receipts.view','receipts.approve','receipts.reject',
                'requests.view','requests.reply',
                'announcements.create','reports.view',
            ],
            ROLE_TEACHER => [
                'courses.view','courses.create','courses.edit','courses.publish',
                'grades.view','grades.edit',
                'attendance.view','attendance.edit',
                'requests.view',
            ],
            ROLE_PARENT  => ['courses.view','grades.view','attendance.view'],
            ROLE_STUDENT => [
                'courses.view','courses.enroll','grades.view','attendance.view',
                'receipts.create','requests.create',
            ],
        ];

        return self::$fallback;
    }

    private static array $_cache     = [];
    private static bool  $_dbChecked = false;
    private static bool  $_dbOk      = false;

    /**
     * النقطة الرئيسية — تُستدعى من Gate::can()
     * يجرب DB أولاً ثم يسقط للـ fallback
     */
    public static function roleHas(int $roleId, string $permission): bool
    {
        $cacheKey = "{$roleId}:{$permission}";
        if (array_key_exists($cacheKey, self::$_cache)) {
            return self::$_cache[$cacheKey];
        }

        // محاولة DB
        if (self::dbAvailable()) {
            $userId   = (int)($_SESSION['user_id'] ?? 0);
            $roleName = self::roleIdToName($roleId);
            $service  = self::getRbacService();
            return self::$_cache[$cacheKey] =
                $service->userCan($userId, $roleId, $roleName, $permission);
        }

        // Fallback: hardcoded
        return self::$_cache[$cacheKey] = self::fallbackHas($roleId, $permission);
    }

    public static function allForRole(int $roleId): array
    {
        if (self::dbAvailable()) {
            $roleName = self::roleIdToName($roleId);
            return self::getRbacService()->getPermissionsForRole($roleName);
        }
        return self::getFallback()[$roleId] ?? [];
    }

    public static function clearCache(): void
    {
        self::$_cache = [];
        // أيضاً امسح cache الـ service إن وُجد
        if (self::$_dbOk) {
            self::getRbacService()->clearCache();
        }
    }

    // ── Internals ──────────────────────────────────────

    private static function dbAvailable(): bool
    {
        if (!self::$_dbChecked) {
            self::$_dbChecked = true;
            try {
                Database::getInstance();
                self::$_dbOk = true;
            } catch (\Throwable) {
                self::$_dbOk = false;
            }
        }
        return self::$_dbOk;
    }

    private static function getRbacService(): \Ruya\App\Services\RbacService
    {
        static $service = null;
        if ($service === null) {
            $service = new \Ruya\App\Services\RbacService();
        }
        return $service;
    }

    private static function roleIdToName(int $roleId): string
    {
        return match ($roleId) {
            ROLE_OWNER       => 'owner',
            ROLE_ADMIN       => 'admin',
            ROLE_INSTITUTION => 'institution',
            ROLE_TEACHER     => 'teacher',
            ROLE_PARENT      => 'parent',
            ROLE_STUDENT     => 'student',
            default          => 'student',
        };
    }

    private static function fallbackHas(int $roleId, string $permission): bool
    {
        static $resolved = [];
        if (!isset($resolved[$roleId])) {
            $chain = match ($roleId) {
                ROLE_OWNER => [ROLE_OWNER, ROLE_ADMIN, ROLE_INSTITUTION, ROLE_TEACHER, ROLE_STUDENT],
                ROLE_ADMIN => [ROLE_ADMIN, ROLE_INSTITUTION],
                default    => [$roleId],
            };
            $all = [];
            foreach ($chain as $r) {
                $all = array_merge($all, self::getFallback()[$r] ?? []);
            }
            $resolved[$roleId] = array_flip(array_unique($all));
        }
        return isset($resolved[$roleId][$permission]);
    }
}
