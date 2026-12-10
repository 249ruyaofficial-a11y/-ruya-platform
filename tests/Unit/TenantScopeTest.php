<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;

/**
 * TenantScopeTest — يختبر Tenant Scope التلقائي في BaseModel
 *
 * الاختبارات بدون DB — نختبر منطق الـ SQL generation فقط
 * عبر anonymous class يكشف الـ protected methods.
 */
class TenantScopeTest extends TestCase
{
    private function makeTenantedModel(bool $tenanted, ?int $institutionId = null): object
    {
        $instId = $institutionId;
        return new class($tenanted, $instId) extends \BaseModel {
            protected string $table  = 'test_table';
            protected string $pk     = 'id';

            public function __construct(bool $t, ?int $iid) {
                // لا نستدعي parent::__construct لتجنب DB في unit tests
                $this->tenanted = $t;
                $this->_testInstId = $iid;
            }

            private ?int $_testInstId;

            protected function tenantId(): ?int {
                return $this->_testInstId;
            }

            // نكشف الـ protected methods للاختبار
            public function publicTenantClause(string $prefix = 'AND'): string {
                return $this->tenantClause($prefix);
            }
            public function publicTenantBindings(): array {
                return $this->tenantBindings();
            }
        };
    }

    // ── tenantClause() ─────────────────────────────

    public function test_tenant_clause_empty_when_not_tenanted(): void
    {
        $model = $this->makeTenantedModel(false);
        $this->assertSame('', $model->publicTenantClause());
    }

    public function test_tenant_clause_empty_when_tenanted_but_no_institution(): void
    {
        $model = $this->makeTenantedModel(true, null);
        $this->assertSame('', $model->publicTenantClause());
    }

    public function test_tenant_clause_adds_institution_id_when_tenanted(): void
    {
        $model  = $this->makeTenantedModel(true, 42);
        $clause = $model->publicTenantClause('AND');
        $this->assertStringContainsString('institution_id', $clause);
        $this->assertSame([42], $model->publicTenantBindings());
        $this->assertStringContainsString('AND', $clause);
    }

    public function test_tenant_clause_uses_where_prefix(): void
    {
        $model  = $this->makeTenantedModel(true, 5);
        $clause = $model->publicTenantClause('WHERE');
        $this->assertStringStartsWith(' WHERE', $clause);
    }

    public function test_tenant_clause_uses_and_prefix_by_default(): void
    {
        $model  = $this->makeTenantedModel(true, 7);
        $clause = $model->publicTenantClause();
        $this->assertStringStartsWith(' AND', $clause);
    }

    // ── Session-based tenantId ─────────────────────

    public function test_tenant_id_from_session(): void
    {
        // نختبر أن institution_id في الـ session يُؤثر على الـ tenant
        $_SESSION['user']           = ['role_id' => ROLE_TEACHER, 'institution_id' => 99];
        $_SESSION['user_id']        = 10;
        $_SESSION['role_id']        = ROLE_TEACHER;
        $_SESSION['institution_id'] = 99;

        // Model حقيقي يقرأ من الـ session
        $model = new class extends \BaseModel {
            protected string $table   = 'test';
            protected bool   $tenanted = true;
            public function __construct() { /* skip DB init */ }
            public function getTenantId(): ?int { return $this->tenantId(); }
        };

        $this->assertSame(99, $model->getTenantId());
    }

    public function test_admin_gets_null_tenant_id(): void
    {
        $_SESSION['user_id'] = 10;
        $_SESSION['user']    = ['role_id' => ROLE_ADMIN, 'institution_id' => 5];
        $_SESSION['role_id'] = ROLE_ADMIN;

        $model = new class extends \BaseModel {
            protected bool $tenanted = true;
            public function __construct() {}
            public function getTenantId(): ?int { return $this->tenantId(); }
        };

        // Admin يرى كل شيء — tenantId يجب أن يكون null
        $this->assertNull($model->getTenantId(),
            'Admin/Owner يجب أن يحصل على null tenant (unrestricted)');
    }

    public function test_owner_gets_null_tenant_id(): void
    {
        $_SESSION['user_id'] = 11;
        $_SESSION['user']    = ['role_id' => ROLE_OWNER, 'institution_id' => 1];
        $_SESSION['role_id'] = ROLE_OWNER;

        $model = new class extends \BaseModel {
            protected bool $tenanted = true;
            public function __construct() {}
            public function getTenantId(): ?int { return $this->tenantId(); }
        };

        $this->assertNull($model->getTenantId());
    }
}
