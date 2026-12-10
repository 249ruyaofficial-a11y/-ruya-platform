<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;
use Ruya\App\Services\RbacService;
use Ruya\App\Contracts\RbacRepositoryInterface;

class RbacServiceTest extends TestCase
{
    private function makeService(array $permMap = [], array $overrides = []): RbacService
    {
        $repo = new class($permMap, $overrides) implements RbacRepositoryInterface {
            public function __construct(private array $perms, private array $overrides) {}
            public function getPermissionsForRole(string $role): array { return $this->perms[$role] ?? []; }
            public function getUserOverrides(int $uid): array { return $this->overrides; }
            public function getUserDynamicRoles(int $uid): array { return []; }
            public function getAllRoles(): array { return []; }
            public function createRole(string $n, string $l, ?int $p): int|false { return 1; }
            public function assignPermissionToRole(int $r, int $p, int $g): bool { return true; }
            public function revokePermissionFromRole(int $r, int $p): bool { return true; }
            public function assignRoleToUser(int $u, int $r, int $a, ?string $e): bool { return true; }
            public function revokeRoleFromUser(int $u, int $r): bool { return true; }
            public function getAllPermissions(): array { return []; }
            public function findPermissionByKey(string $k): ?array { return ['permission_id'=>1,'key'=>$k,'label_ar'=>$k,'category'=>'test']; }
        };
        return new RbacService($repo);
    }

    // ── userCan ────────────────────────────────────────

    public function test_user_can_returns_true_when_role_has_permission(): void
    {
        $svc = $this->makeService(['teacher' => ['grades.edit', 'courses.view']]);
        $this->assertTrue($svc->userCan(1, ROLE_TEACHER, 'teacher', 'grades.edit'));
    }

    public function test_user_can_returns_false_when_role_lacks_permission(): void
    {
        $svc = $this->makeService(['student' => ['courses.view']]);
        $this->assertFalse($svc->userCan(1, ROLE_STUDENT, 'student', 'grades.edit'));
    }

    public function test_user_override_granted_takes_precedence(): void
    {
        $svc = $this->makeService(
            ['student' => []],
            [['permission' => 'system.settings', 'granted' => true]]
        );
        $this->assertTrue($svc->userCan(1, ROLE_STUDENT, 'student', 'system.settings'));
    }

    public function test_user_override_revoked_takes_precedence(): void
    {
        $svc = $this->makeService(
            ['admin' => ['system.settings']],
            [['permission' => 'system.settings', 'granted' => false]]
        );
        $this->assertFalse($svc->userCan(1, ROLE_ADMIN, 'admin', 'system.settings'));
    }

    // ── Cache ──────────────────────────────────────────

    public function test_cache_prevents_duplicate_resolution(): void
    {
        $callCount = 0;
        $repo = new class($callCount) implements RbacRepositoryInterface {
            public function __construct(private int &$calls) {}
            public function getPermissionsForRole(string $r): array {
                $this->calls++;
                return ['courses.view'];
            }
            public function getUserOverrides(int $u): array { return []; }
            public function getUserDynamicRoles(int $u): array { return []; }
            public function getAllRoles(): array { return []; }
            public function createRole(string $n, string $l, ?int $p): int|false { return 1; }
            public function assignPermissionToRole(int $r, int $p, int $g): bool { return true; }
            public function revokePermissionFromRole(int $r, int $p): bool { return true; }
            public function assignRoleToUser(int $u, int $r, int $a, ?string $e): bool { return true; }
            public function revokeRoleFromUser(int $u, int $r): bool { return true; }
            public function getAllPermissions(): array { return []; }
            public function findPermissionByKey(string $k): ?array { return null; }
        };

        $svc = new RbacService($repo);
        $svc->userCan(1, ROLE_TEACHER, 'teacher', 'courses.view');
        $svc->userCan(1, ROLE_TEACHER, 'teacher', 'courses.view');  // cached

        $this->assertSame(1, $callCount, 'Cache يجب أن يمنع استدعاء getPermissionsForRole مرتين');
    }

    public function test_clear_cache_resets_state(): void
    {
        $svc = $this->makeService(['teacher' => ['courses.view']]);
        $svc->userCan(1, ROLE_TEACHER, 'teacher', 'courses.view');
        $svc->clearCache();

        // بعد clearCache: يجب أن يُعيد التحقق
        $result = $svc->userCan(1, ROLE_TEACHER, 'teacher', 'courses.view');
        $this->assertTrue($result);
    }

    // ── createRole ─────────────────────────────────────

    public function test_create_role_returns_success(): void
    {
        $svc    = $this->makeService();
        $result = $svc->createRole('content_manager', 'مدير المحتوى', 1);
        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('role_id', $result);
    }
}
