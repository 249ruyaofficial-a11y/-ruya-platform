<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;

class TenantMiddlewareTest extends TestCase
{
    // ── scopeToCurrentTenant ──────────────────────────

    public function test_scope_adds_institution_id_for_non_admin(): void
    {
        $_SESSION['user_id']      = 10;
        $_SESSION['role_id']      = ROLE_TEACHER;
        $_SESSION['institution_id'] = 5;

        $conditions = [];
        $params     = [];
        $types      = '';

        \Ruya\Http\TenantMiddleware::scopeToCurrentTenant($conditions, $params, $types);

        $this->assertContains('institution_id = ?', $conditions);
        $this->assertContains(5, $params);
        $this->assertStringContainsString('i', $types);
    }

    public function test_scope_skips_for_admin(): void
    {
        $_SESSION['user_id']      = 1;
        $_SESSION['role_id']      = ROLE_ADMIN;
        $_SESSION['institution_id'] = 5;

        $conditions = [];
        $params     = [];
        $types      = '';

        \Ruya\Http\TenantMiddleware::scopeToCurrentTenant($conditions, $params, $types);

        $this->assertEmpty($conditions, 'Admin يجب أن يرى كل المؤسسات');
    }

    public function test_scope_skips_for_owner(): void
    {
        $_SESSION['user_id']      = 1;
        $_SESSION['role_id']      = ROLE_OWNER;
        $_SESSION['institution_id'] = 1;

        $conditions = [];
        $params     = [];
        $types      = '';

        \Ruya\Http\TenantMiddleware::scopeToCurrentTenant($conditions, $params, $types);

        $this->assertEmpty($conditions);
    }

    public function test_scope_fails_closed_when_no_institution(): void
    {
        $_SESSION['user_id']      = 10;
        $_SESSION['role_id']      = ROLE_TEACHER;
        $_SESSION['institution_id'] = 0;

        $conditions = [];
        $params     = [];
        $types      = '';

        $this->expectException(\RuntimeException::class);
        \Ruya\Http\TenantMiddleware::scopeToCurrentTenant($conditions, $params, $types);
    }
}
