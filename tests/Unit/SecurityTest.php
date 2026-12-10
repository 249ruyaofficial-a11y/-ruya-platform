<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;

class SecurityTest extends TestCase
{
    // ── sanitizeString ─────────────────────────────
    public function test_sanitize_removes_script_tag(): void
    {
        $r = \Security::sanitizeString('<script>alert(1)</script>Hello');
        $this->assertStringNotContainsString('<script>', $r);
        $this->assertStringContainsString('Hello', $r);
    }

    public function test_sanitize_does_not_double_encode_for_db(): void
    {
        // sanitizeString is for DB storage — should NOT htmlspecialchars
        $r = \Security::sanitizeString("Hello & World");
        // Should store as-is (HTML escaping happens at output)
        $this->assertStringContainsString('&', $r);
    }

    public function test_escape_html_encodes_for_output(): void
    {
        $r = \Security::e('<script>alert(1)</script>');
        $this->assertStringContainsString('&lt;', $r);
        $this->assertStringNotContainsString('<script>', $r);
    }

    public function test_validate_upload_blocks_php_extension(): void
    {
        $file = ['error' => 0, 'size' => 100, 'name' => 'shell.php', 'tmp_name' => ''];
        $errors = \Security::validateUpload($file, ['extensions' => ['jpg','png','pdf']]);
        $this->assertNotEmpty($errors);
    }

    public function test_sanitize_respects_max_length(): void
    {
        $r = \Security::sanitizeString(str_repeat('a', 300), 100);
        $this->assertLessThanOrEqual(100, mb_strlen($r));
    }

    public function test_sanitize_removes_null_bytes(): void
    {
        $r = \Security::sanitizeString("hello\x00world");
        $this->assertStringNotContainsString("\x00", $r);
    }

    public function test_sanitize_empty_string(): void
    {
        $this->assertSame('', \Security::sanitizeString(''));
    }

    // ── validatePassword ───────────────────────────
    public function test_password_weak_returns_errors(): void
    {
        $this->assertNotEmpty(\Security::validatePassword('short'));
        $this->assertNotEmpty(\Security::validatePassword('alllowercase1'));
        $this->assertNotEmpty(\Security::validatePassword('ALLUPPERCASE1'));
        $this->assertNotEmpty(\Security::validatePassword('NoNumbers!'));
    }

    public function test_password_strong_passes(): void
    {
        $this->assertEmpty(\Security::validatePassword('StrongPass123!'));
        $this->assertEmpty(\Security::validatePassword('Secure$2024Pass'));
    }

    // ── safeFilename ───────────────────────────────
    public function test_safe_filename_has_correct_extension(): void
    {
        $name = \Security::safeFilename('jpg');
        $this->assertStringEndsWith('.jpg', $name);
        $this->assertGreaterThan(10, strlen($name));
    }

    public function test_safe_filename_is_random(): void
    {
        $this->assertNotSame(\Security::safeFilename('pdf'), \Security::safeFilename('pdf'));
    }

    public function test_safe_filename_rejects_php_extension(): void
    {
        $name = \Security::safeFilename('php');
        $this->assertStringNotContainsString('.php', $name);
        $this->assertStringEndsWith('.bin', $name);
    }

    public function test_safe_filename_rejects_phtml(): void
    {
        $name = \Security::safeFilename('phtml');
        $this->assertStringNotContainsString('.phtml', $name);
    }

    public function test_safe_filename_rejects_exe(): void
    {
        $name = \Security::safeFilename('exe');
        $this->assertStringEndsWith('.bin', $name);
    }

    // ── CSRF token ─────────────────────────────────
    public function test_csrf_token_is_64_chars(): void
    {
        $token = \Security::csrfToken();
        $this->assertEquals(64, strlen($token));
    }

    public function test_csrf_token_consistent_in_request(): void
    {
        $t1 = \Security::csrfToken();
        $t2 = \Security::csrfToken();
        $this->assertSame($t1, $t2);
    }

    public function test_csrf_verify_passes_correct_token(): void
    {
        $token = \Security::csrfToken();
        $this->assertTrue(\Security::verifyCsrf($token));
    }

    public function test_csrf_verify_fails_wrong_token(): void
    {
        \Security::csrfToken();
        $this->assertFalse(\Security::verifyCsrf('wrong'));
        $this->assertFalse(\Security::verifyCsrf(''));
    }

    // ── Headers injection ──────────────────────────
    public function test_sanitize_strips_header_injection(): void
    {
        $evil = "value\r\nX-Injected: hack";
        $r    = \Security::sanitizeString($evil, 200);
        $this->assertStringNotContainsString("\r\n", $r);
    }

    // ── XSS ────────────────────────────────────────
    public function test_sanitize_strips_event_handlers(): void
    {
        $r = \Security::sanitizeString('<img src=x onerror=alert(1)>');
        $this->assertStringNotContainsString('onerror', $r);
    }
}
