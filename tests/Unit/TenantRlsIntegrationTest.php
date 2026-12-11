<?php
namespace Ruya\Tests\Unit;

use Ruya\Tenant\TenantContext;
use Ruya\Core\AuthDatabase;
use Ruya\Tests\Support\TestCase;

/**
 * These are PostgreSQL integration tests (not SQL-source assertions).
 * CI provisions two isolated institutions and runs this suite as ruya_app.
 */
class TenantRlsIntegrationTest extends TestCase
{
    private \Database $db;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $_SESSION = [];
        $this->db = \Database::getInstance();
    }

    protected function tearDown(): void
    {
        if ($this->db->getConnection()->inTransaction()) {
            $this->db->rollback();
        }
        TenantContext::reset();
        $_SESSION = [];
        parent::tearDown();
    }

    public function test_courses_are_isolated_between_two_institutions(): void
    {
        $tenantA = TenantContext::as(910001, fn() =>
            $this->db->fetchAll(
                'SELECT title FROM courses WHERE course_id IN (?, ?) ORDER BY course_id',
                'ii', 920001, 920002
            )
        );
        $tenantB = TenantContext::as(910002, fn() =>
            $this->db->fetchAll(
                'SELECT title FROM courses WHERE course_id IN (?, ?) ORDER BY course_id',
                'ii', 920001, 920002
            )
        );

        $this->assertSame(['Tenant A course'], array_column($tenantA, 'title'));
        $this->assertSame(['Tenant B course'], array_column($tenantB, 'title'));
    }

    public function test_institutions_table_is_scoped_by_institution_primary_key(): void
    {
        $tenantA = TenantContext::as(910001, fn() =>
            $this->db->fetchAll(
                'SELECT institution_id FROM institutions WHERE institution_id IN (?, ?) ORDER BY institution_id',
                'ii', 910001, 910002
            )
        );

        $this->assertSame([910001], array_map(
            'intval',
            array_column($tenantA, 'institution_id')
        ));
    }

    public function test_users_are_visible_only_to_their_tenant_via_app_role(): void
    {
        $tenantA = TenantContext::as(910001, fn() =>
            $this->db->fetchAll(
                'SELECT user_id FROM users WHERE user_id IN (?, ?) ORDER BY user_id',
                'ii', 910003, 910004
            )
        );

        $this->assertSame([910003], array_map('intval', array_column($tenantA, 'user_id')));

        $authLookup = AuthDatabase::fetchOne(
            'SELECT COUNT(*) AS total FROM users WHERE user_id IN (?, ?)',
            'ii', 910003, 910004
        );
        $this->assertSame(2, (int)$authLookup['total']);
    }

    public function test_authentication_role_has_no_privilege_on_tenant_business_tables(): void
    {
        $privilege = AuthDatabase::fetchOne(
            "SELECT has_table_privilege(current_user, 'public.courses', 'SELECT') AS can_read"
        );

        $this->assertFalse(filter_var($privilege['can_read'], FILTER_VALIDATE_BOOLEAN));
    }

    public function test_identity_role_creates_user_and_first_membership_atomically(): void
    {
        $userId = TenantContext::as(910001, fn() => AuthDatabase::createUser([
            'username' => 'rls-created-user',
            'email' => 'rls-created-user@example.test',
            'password' => password_hash('RlsTestPass123!', PASSWORD_DEFAULT),
            'role_id' => 6,
        ], 910001, 'student'));

        $visible = TenantContext::as(910001, fn() =>
            $this->db->fetchOne('SELECT user_id FROM users WHERE user_id=?', 'i', $userId)
        );
        $this->assertSame($userId, (int)$visible['user_id']);
    }

    public function test_cross_tenant_insert_is_rejected_by_postgresql(): void
    {
        $result = TenantContext::as(910001, fn() =>
            $this->db->query(
                'INSERT INTO courses (institution_id, instructor_id, title) VALUES (?, ?, ?)',
                'iis', 910002, 1, 'forbidden cross-tenant course'
            )
        );

        $this->assertFalse($result, 'RLS WITH CHECK must reject a cross-tenant insert');
    }

    public function test_explicit_system_bypass_can_read_across_tenants(): void
    {
        $rows = TenantContext::withoutScope(fn() =>
            $this->db->fetchAll(
                'SELECT title FROM courses WHERE course_id IN (?, ?) ORDER BY course_id',
                'ii', 920001, 920002
            )
        );

        $this->assertSame(
            ['Tenant A course', 'Tenant B course'],
            array_column($rows, 'title')
        );
    }

    public function test_cached_query_results_never_cross_tenant_context(): void
    {
        $sql = "SELECT c.title, series.n
                FROM public.courses c
                CROSS JOIN generate_series(1, 6) AS series(n)
                WHERE c.course_id IN (?, ?)
                ORDER BY c.course_id, series.n /* tenant cache isolation */";

        $this->db->clearCache();
        $tenantA = TenantContext::as(910001, fn() =>
            $this->db->cachedFetchAll(60, $sql, 'ii', 920001, 920002)
        );
        $tenantB = TenantContext::as(910002, fn() =>
            $this->db->cachedFetchAll(60, $sql, 'ii', 920001, 920002)
        );

        $this->assertSame(array_fill(0, 6, 'Tenant A course'), array_column($tenantA, 'title'));
        $this->assertSame(array_fill(0, 6, 'Tenant B course'), array_column($tenantB, 'title'));
    }

    public function test_cached_pre_tenant_memberships_are_separated_by_user(): void
    {
        $sql = "SELECT iu.institution_id, series.n
                FROM public.institution_users iu
                CROSS JOIN generate_series(1, 6) AS series(n)
                WHERE iu.role_in_inst = 'student'
                ORDER BY iu.institution_id, series.n /* user cache isolation */";

        $this->db->clearCache();
        $_SESSION['user_id'] = 910003;
        $userA = $this->db->cachedFetchAll(60, $sql);
        $_SESSION['user_id'] = 910004;
        $userB = $this->db->cachedFetchAll(60, $sql);

        $this->assertSame(array_fill(0, 6, 910001), array_map('intval', array_column($userA, 'institution_id')));
        $this->assertSame(array_fill(0, 6, 910002), array_map('intval', array_column($userB, 'institution_id')));
    }

    public function test_missing_tenant_context_fails_closed_for_private_courses(): void
    {
        TenantContext::reset();
        $_SESSION = [];

        $rows = $this->db->fetchAll(
            'SELECT course_id FROM courses WHERE institution_id IS NOT NULL AND course_id IN (?, ?)',
            'ii', 920001, 920002
        );

        $this->assertSame([], $rows);
    }

    public function test_authenticated_user_can_resolve_own_memberships_before_tenant_selection(): void
    {
        $_SESSION['user_id'] = 1;

        $rows = $this->db->fetchAll(
            'SELECT institution_id FROM institution_users WHERE user_id=? ORDER BY institution_id',
            'i', 1
        );

        $this->assertSame([910001, 910002], array_map(
            'intval',
            array_column($rows, 'institution_id')
        ));
    }

    public function test_transaction_cannot_switch_tenant_context_midway(): void
    {
        TenantContext::as(910001, function (): void {
            $this->db->beginTransaction();
            try {
                TenantContext::as(910002, function (): void {
                    $this->expectException(\LogicException::class);
                    $this->db->fetchOne('SELECT course_id FROM courses WHERE course_id=?', 'i', 920002);
                });
            } finally {
                if ($this->db->getConnection()->inTransaction()) {
                    $this->db->rollback();
                }
            }
        });
    }

    public function test_course_child_rows_inherit_parent_course_tenant(): void
    {
        $tenantA = TenantContext::as(910001, fn() =>
            $this->db->fetchAll(
                'SELECT title FROM course_sections WHERE section_id IN (?, ?) ORDER BY section_id',
                'ii', 930001, 930002
            )
        );

        $this->assertSame(['Tenant A section'], array_column($tenantA, 'title'));
    }
}
