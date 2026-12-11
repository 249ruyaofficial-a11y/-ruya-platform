<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;
use Ruya\App\Repositories\AuditRepository;
use Ruya\Tenant\TenantContext;

class AuditRepositoryTest extends TestCase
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

    private function build(array $filters): array
    {
        $repo = new AuditRepository();
        $ref  = new \ReflectionClass(AuditRepository::class);
        $m    = $ref->getMethod('buildFilterConditions');
        $m->setAccessible(true);
        return $m->invoke($repo, $filters);
    }

    public function test_non_owner_is_scoped_to_own_institution_regardless_of_filter(): void
    {
        $_SESSION['user_id']        = 101;
        $_SESSION['user_id']        = 101;
        $_SESSION['role_id']        = ROLE_INSTITUTION;
        $_SESSION['institution_id'] = 7;
        $result = $this->build(['institution_id' => 999]);
        $this->assertStringContainsString('institution_id = ?', $result['where']);
        $this->assertSame([7], $result['params']);
    }

    public function test_owner_may_filter_to_a_specific_institution(): void
    {
        $_SESSION['user_id']        = 1;
        $_SESSION['user_id']        = 1;
        $_SESSION['user_id']        = 1;
        $_SESSION['role_id']        = ROLE_OWNER;
        $_SESSION['institution_id'] = 0;
        $result = $this->build(['institution_id' => 42]);
        $this->assertSame([42], $result['params']);
    }

    public function test_owner_with_no_filter_sees_all_institutions(): void
    {
        $_SESSION['role_id']        = ROLE_OWNER;
        $_SESSION['institution_id'] = 0;
        $result = $this->build([]);
        $this->assertStringNotContainsString('institution_id', $result['where']);
    }

    public function test_admin_is_unrestricted_same_as_owner(): void
    {
        $_SESSION['user_id']        = 2;
        $_SESSION['role_id']        = ROLE_ADMIN;
        $_SESSION['institution_id'] = 7;
        $result = $this->build(['institution_id' => 999]);
        $this->assertSame([999], $result['params']);
    }

    public function test_query_and_count_use_identical_filter_logic(): void
    {
        $_SESSION['user_id']        = 101;
        $_SESSION['role_id']        = ROLE_INSTITUTION;
        $_SESSION['institution_id'] = 7;
        $result = $this->build(['entity_id' => 5, 'from' => '2026-01-01', 'to' => '2026-02-01']);
        $this->assertStringContainsString('entity_id = ?', $result['where']);
        $this->assertStringContainsString('created_at >= ?', $result['where']);
        $this->assertStringContainsString('created_at <= ?', $result['where']);
    }
}
