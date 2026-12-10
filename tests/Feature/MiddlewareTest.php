<?php
namespace Ruya\Tests\Feature;

use Ruya\Tests\Support\TestCase;

class MiddlewareTest extends TestCase
{
    // ── Auth check ─────────────────────────────────
    public function test_auth_check_false_without_session(): void
    {
        unset($_SESSION['user_id']);
        $this->assertFalse(\Auth::check());
    }

    public function test_auth_check_true_with_session(): void
    {
        $this->actingAs(1, ROLE_STUDENT);
        $this->assertTrue(\Auth::check());
    }

    // ── Gate::hasRole ─────────────────────────────
    public function test_has_role_exact_match(): void
    {
        $this->actingAs(1, ROLE_ADMIN);
        $this->assertTrue(\Gate::hasRole(ROLE_ADMIN));
        $this->assertFalse(\Gate::hasRole(ROLE_STUDENT));
    }

    // ── CSRF ───────────────────────────────────────
    public function test_csrf_token_presence(): void
    {
        $token = \Auth::csrfToken();
        $this->assertNotEmpty($token);
    }

    public function test_csrf_verify_correct(): void
    {
        $token = \Auth::csrfToken();
        $this->assertTrue(\Auth::verifyCsrf($token));
    }

    public function test_csrf_verify_fails_tampered(): void
    {
        \Auth::csrfToken();
        $this->assertFalse(\Auth::verifyCsrf('tampered_value_xxxxxxx'));
    }

    public function test_csrf_verify_fails_empty(): void
    {
        $this->assertFalse(\Auth::verifyCsrf(''));
    }

    // ── Rate limiter key building ──────────────────
    public function test_rate_limit_key_deterministic(): void
    {
        $_SERVER['REMOTE_ADDR'] = '1.2.3.4';
        $k1 = \RateLimiter::buildEndpointKey('login');
        $k2 = \RateLimiter::buildEndpointKey('login');
        $this->assertSame($k1, $k2);
    }

    public function test_different_types_different_keys(): void
    {
        $_SERVER['REMOTE_ADDR'] = '1.2.3.4';
        $k1 = \RateLimiter::buildEndpointKey('login');
        $k2 = \RateLimiter::buildEndpointKey('register');
        $this->assertNotSame($k1, $k2);
    }

    // ── Middleware::run stack ─────────────────────
    public function test_middleware_run_does_not_throw_for_known(): void
    {
        $this->actingAs(1, ROLE_ADMIN);
        $_SERVER['HTTPS']        = 'on';
        $_SERVER['REQUEST_METHOD'] = 'GET'; // skip csrf

        // Should not throw for known middleware with valid session
        $threw = false;
        try {
            \Middleware::run(['auth', 'https']);
        } catch (\Throwable $e) {
            $threw = true;
        }
        $this->assertFalse($threw);
    }

    // ── Permissions inheritance ───────────────────
    public function test_owner_has_admin_permissions(): void
    {
        $ownerPerms = \Permissions::allForRole(ROLE_OWNER);
        $adminPerms = \Permissions::allForRole(ROLE_ADMIN);

        foreach ($adminPerms as $perm) {
            $this->assertContains($perm, $ownerPerms, "Owner missing admin perm: {$perm}");
        }
    }

    public function test_student_does_not_have_admin_permissions(): void
    {
        $studentPerms = \Permissions::allForRole(ROLE_STUDENT);
        $adminPerms   = \Permissions::allForRole(ROLE_ADMIN);

        // Students should not have admin-only permissions
        $adminOnly = array_diff($adminPerms, $studentPerms);
        $this->assertNotEmpty($adminOnly, 'Admin should have unique permissions students do not');
    }
}
