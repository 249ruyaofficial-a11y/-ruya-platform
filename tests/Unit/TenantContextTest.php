<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;
use Ruya\Tenant\TenantContext;

class TenantContextTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        $_SESSION = [];
        parent::tearDown();
    }


    public function test_missing_tenant_context_fails_closed(): void
    {
        $this->expectException(\RuntimeException::class);
        TenantContext::id();
    }

    public function test_job_payload_rejects_cross_tenant_override(): void
    {
        $_SESSION['user_id'] = 1003;
        $_SESSION['role_id'] = ROLE_TEACHER;
        $_SESSION['institution_id'] = 42;

        $this->expectException(\RuntimeException::class);
        TenantContext::forJob(['institution_id' => 99]);
    }

    public function test_job_payload_contains_authenticated_tenant(): void
    {
        $_SESSION['user_id'] = 1004;
        $_SESSION['role_id'] = ROLE_TEACHER;
        $_SESSION['institution_id'] = 42;

        $this->assertSame(['institution_id' => 42], TenantContext::forJob([]));
    }

    public function test_add_scope_adds_condition_for_regular_role(): void
    {
        $_SESSION['user_id']        = 1001;
        $_SESSION['role_id']        = ROLE_TEACHER;
        $_SESSION['institution_id'] = 42;

        $where = []; $params = []; $types = '';
        $added = TenantContext::addScope($where, $params, $types, 'c.institution_id');

        $this->assertTrue($added);
        $this->assertSame(['c.institution_id = ?'], $where);
        $this->assertSame([42], $params);
        $this->assertSame('i', $types);
    }

    public function test_add_scope_noop_for_admin(): void
    {
        $_SESSION['user_id']        = 1;
        $_SESSION['role_id']        = ROLE_ADMIN;
        $_SESSION['institution_id'] = 42;

        $where = []; $params = []; $types = '';
        $added = TenantContext::addScope($where, $params, $types, 'c.institution_id');

        $this->assertFalse($added);
        $this->assertSame([], $where);
    }

    public function test_add_scope_rejects_invalid_column_name(): void
    {
        $_SESSION['user_id']        = 1001;
        $_SESSION['role_id']        = ROLE_TEACHER;
        $_SESSION['institution_id'] = 42;
        $where = []; $params = []; $types = '';

        $this->expectException(\InvalidArgumentException::class);
        TenantContext::addScope($where, $params, $types, 'c.institution_id; DROP TABLE grades');
    }

    public function test_assert_owns_passes_when_same_institution(): void
    {
        $_SESSION['user_id']        = 1002;
        $_SESSION['role_id']        = ROLE_INSTITUTION;
        $_SESSION['institution_id'] = 7;
        TenantContext::assertOwns(7, 'grades.post');
        $this->assertTrue(true);
    }

    public function test_assert_owns_throws_on_cross_tenant_resource(): void
    {
        $_SESSION['user_id']        = 1002;
        $_SESSION['role_id']        = ROLE_INSTITUTION;
        $_SESSION['institution_id'] = 7;
        $this->expectException(\RuntimeException::class);
        TenantContext::assertOwns(9, 'grades.post');
    }

    public function test_assert_owns_allows_admin_cross_tenant(): void
    {
        $_SESSION['user_id']        = 1;
        $_SESSION['role_id']        = ROLE_ADMIN;
        $_SESSION['institution_id'] = 7;
        TenantContext::assertOwns(9, 'grades.post');
        $this->assertTrue(true);
    }
}
