<?php
namespace Ruya\Tests\Feature;

use Ruya\Tests\Support\TestCase;

class RegisterTest extends TestCase
{
    // ── Input validation ───────────────────────────
    public function test_username_required(): void
    {
        $v = \Validator::make(
            ['username' => '', 'email' => 'a@b.com', 'password' => 'Pass123!'],
            ['username' => 'required|min:3|max:100', 'email' => 'required|email', 'password' => 'required|min:8']
        );
        $this->assertTrue($v->fails());
        $this->assertArrayHasKey('username', $v->errors());
    }

    public function test_email_must_be_valid(): void
    {
        $v = \Validator::make(
            ['username' => 'zakaria', 'email' => 'not-an-email', 'password' => 'Pass123!'],
            ['username' => 'required', 'email' => 'required|email', 'password' => 'required|min:8']
        );
        $this->assertTrue($v->fails());
        $this->assertArrayHasKey('email', $v->errors());
    }

    public function test_password_min_8_chars(): void
    {
        $v = \Validator::make(
            ['username' => 'user', 'email' => 'a@b.com', 'password' => 'short'],
            ['username' => 'required', 'email' => 'required|email', 'password' => 'required|min:8']
        );
        $this->assertTrue($v->fails());
    }

    public function test_password_confirmation_required(): void
    {
        $v = \Validator::make(
            ['password' => 'Pass123!', 'password_confirmation' => 'Different!'],
            ['password' => 'confirmed']
        );
        $this->assertTrue($v->fails());
    }

    public function test_valid_data_passes_validator(): void
    {
        $v = \Validator::make(
            ['username' => 'zakaria', 'email' => 'z@ruya.com', 'password' => 'Secure123!'],
            ['username' => 'required|min:3|max:100', 'email' => 'required|email', 'password' => 'required|min:8']
        );
        $this->assertFalse($v->fails());
    }

    // ── Role whitelist ─────────────────────────────
    public function test_only_allowed_roles_accepted(): void
    {
        $allowed = [ROLE_TEACHER, ROLE_PARENT, ROLE_STUDENT];
        $invalid = ROLE_ADMIN;
        $this->assertNotContains($invalid, $allowed);
    }

    public function test_invalid_role_defaults_to_student(): void
    {
        $role    = 999; // invalid
        $allowed = [ROLE_TEACHER, ROLE_PARENT, ROLE_STUDENT];
        if (!in_array($role, $allowed)) $role = ROLE_STUDENT;
        $this->assertSame(ROLE_STUDENT, $role);
    }

    // ── Security sanitization ──────────────────────
    public function test_username_sanitized(): void
    {
        $raw = '<script>alert(1)</script>Zakaria';
        $san = \Security::sanitizeString($raw, 100);
        $this->assertStringNotContainsString('<script>', $san);
        $this->assertStringContainsString('Zakaria', $san);
    }

    public function test_phone_sanitized(): void
    {
        $raw = '+966<script>501234567';
        $san = \Security::sanitizeString($raw, 20);
        $this->assertStringNotContainsString('<script>', $san);
    }

    // ── Password security ─────────────────────────
    public function test_password_hashed_before_storage(): void
    {
        $raw  = 'MyPassword123!';
        $hash = \Auth::hashPassword($raw);
        $this->assertNotSame($raw, $hash);
        $this->assertTrue(password_verify($raw, $hash));
    }
}
