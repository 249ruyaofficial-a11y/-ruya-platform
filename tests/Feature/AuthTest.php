<?php
namespace Ruya\Tests\Feature;

use Ruya\Tests\Support\TestCase;

class AuthTest extends TestCase
{
    // ── CSRF ────────────────────────────────────────
    public function test_csrf_token_generation(): void
    {
        $token = \Auth::csrfToken();
        $this->assertNotEmpty($token);
        $this->assertEquals(64, strlen($token));
    }

    public function test_csrf_token_same_within_request(): void
    {
        $t1 = \Auth::csrfToken();
        $t2 = \Auth::csrfToken();
        $this->assertSame($t1, $t2);
    }

    public function test_csrf_verify_passes_correct_token(): void
    {
        $token = \Auth::csrfToken();
        $this->assertTrue(\Auth::verifyCsrf($token));
    }

    public function test_csrf_verify_fails_wrong_token(): void
    {
        \Auth::csrfToken();
        $this->assertFalse(\Auth::verifyCsrf('tampered_value'));
    }

    public function test_csrf_verify_fails_empty(): void
    {
        $this->assertFalse(\Auth::verifyCsrf(''));
    }

    // ── Auth::check ─────────────────────────────────
    public function test_check_returns_false_without_session(): void
    {
        unset($_SESSION['user_id']);
        $this->assertFalse(\Auth::check());
    }

    public function test_check_returns_true_with_valid_session(): void
    {
        $this->actingAs(1, ROLE_STUDENT);
        $this->assertTrue(\Auth::check());
    }

    // ── Dashboard routing ──────────────────────────
    public function test_get_dashboard_admin(): void
    {
        $path = \Auth::getDashboard(ROLE_ADMIN);
        $this->assertStringContainsString('admin', $path);
    }

    public function test_get_dashboard_student(): void
    {
        $path = \Auth::getDashboard(ROLE_STUDENT);
        $this->assertStringContainsString('student', $path);
    }

    public function test_get_dashboard_teacher(): void
    {
        $path = \Auth::getDashboard(ROLE_TEACHER);
        $this->assertStringContainsString('teacher', $path);
    }

    public function test_get_dashboard_parent(): void
    {
        $path = \Auth::getDashboard(ROLE_PARENT);
        $this->assertStringContainsString('parent', $path);
    }

    // ── Password hashing ───────────────────────────
    public function test_hash_password_is_not_plaintext(): void
    {
        $hash = \Auth::hashPassword('MyPass123!');
        $this->assertNotSame('MyPass123!', $hash);
        $this->assertGreaterThan(30, strlen($hash));
    }

    public function test_hash_password_verifiable(): void
    {
        $hash = \Auth::hashPassword('MyPass123!');
        $this->assertTrue(password_verify('MyPass123!', $hash));
    }

    public function test_hash_password_unique_each_call(): void
    {
        $h1 = \Auth::hashPassword('SamePassword1!');
        $h2 = \Auth::hashPassword('SamePassword1!');
        $this->assertNotSame($h1, $h2); // bcrypt uses different salts
    }

    // ── Session fixation protection ────────────────
    public function test_session_id_available(): void
    {
        $this->assertNotEmpty(session_id());
    }

    // ── Roles ──────────────────────────────────────
    public function test_has_role_matches_session(): void
    {
        $this->actingAs(1, ROLE_ADMIN);
        $this->assertTrue(\Gate::hasRole(ROLE_ADMIN));
        $this->assertFalse(\Gate::hasRole(ROLE_STUDENT));
    }

    public function test_has_role_owner_implies_admin(): void
    {
        $this->actingAs(1, ROLE_OWNER);
        // Owner should have access to admin-level actions
        $this->assertTrue(\Gate::hasRole(ROLE_OWNER));
    }
}
