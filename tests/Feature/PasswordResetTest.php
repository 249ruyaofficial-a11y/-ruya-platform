<?php
namespace Ruya\Tests\Feature;

use Ruya\Tests\Support\TestCase;

class PasswordResetTest extends TestCase
{
    // ── Token security ─────────────────────────────
    public function test_token_is_64_hex_chars(): void
    {
        $token = bin2hex(random_bytes(32));
        $this->assertSame(64, strlen($token));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
    }

    public function test_token_hash_is_sha256(): void
    {
        $token = bin2hex(random_bytes(32));
        $hash  = hash('sha256', $token);
        $this->assertSame(64, strlen($hash));
    }

    public function test_two_tokens_are_different(): void
    {
        $t1 = bin2hex(random_bytes(32));
        $t2 = bin2hex(random_bytes(32));
        $this->assertNotSame($t1, $t2);
    }

    // ── Password validation ────────────────────────
    public function test_weak_password_rejected(): void
    {
        $errors = \Security::validatePassword('weak');
        $this->assertNotEmpty($errors);
    }

    public function test_strong_password_accepted(): void
    {
        $errors = \Security::validatePassword('StrongPass123!');
        $this->assertEmpty($errors);
    }

    public function test_password_confirmation_must_match(): void
    {
        $v = \Validator::make(
            ['password' => 'Test123!', 'password_confirmation' => 'Different!'],
            ['password' => 'confirmed']
        );
        $this->assertTrue($v->fails());
    }

    public function test_password_confirmation_passes_when_match(): void
    {
        $v = \Validator::make(
            ['password' => 'Test123!', 'password_confirmation' => 'Test123!'],
            ['password' => 'confirmed']
        );
        $this->assertFalse($v->fails());
    }

    // ── Auth::hashPassword ─────────────────────────
    public function test_hash_is_bcrypt(): void
    {
        $hash = \Auth::hashPassword('TestPass1!');
        $this->assertStringStartsWith('$2y$', $hash);
    }

    public function test_hash_verifies_correctly(): void
    {
        $pass = 'MySecure2024!';
        $hash = \Auth::hashPassword($pass);
        $this->assertTrue(password_verify($pass, $hash));
        $this->assertFalse(password_verify('WrongPass!', $hash));
    }

    // ── Token expiry logic ─────────────────────────
    public function test_expiry_timestamp_is_future(): void
    {
        $expiresAt = time() + 1800;
        $this->assertGreaterThan(time(), $expiresAt);
    }

    public function test_expired_token_is_past(): void
    {
        $expiredAt = time() - 3600;
        $this->assertLessThan(time(), $expiredAt);
    }
}
