<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;

/**
 * AliasesTest — يتحقق أن backward-compat aliases تعمل
 * بعد إضافة namespace Ruya\Core لـ core/ classes.
 *
 * الهدف: أي كود قديم يستخدم \Security أو \Database
 * يجب أن يستمر في العمل بدون تعديل.
 */
class AliasesTest extends TestCase
{
    // ── Alias existence ────────────────────────────

    public function test_database_alias_resolves(): void
    {
        $this->assertTrue(class_exists('Database'),
            'Database alias يجب أن يكون موجوداً');
        $this->assertSame(\Ruya\Core\Database::class,
            (new \ReflectionClass('Database'))->getName(),
            'Database alias يجب أن يُشير لـ Ruya\Core\Database');
    }

    public function test_security_alias_resolves(): void
    {
        $this->assertTrue(class_exists('Security'),
            'Security alias يجب أن يكون موجوداً');
    }

    public function test_auth_alias_resolves(): void
    {
        $this->assertTrue(class_exists('Auth'),
            'Auth alias يجب أن يكون موجوداً');
    }

    public function test_logger_alias_resolves(): void
    {
        $this->assertTrue(class_exists('Logger'),
            'Logger alias يجب أن يكون موجوداً');
    }

    public function test_validator_alias_resolves(): void
    {
        $this->assertTrue(class_exists('Validator'),
            'Validator alias يجب أن يكون موجوداً');
    }

    public function test_rate_limiter_alias_resolves(): void
    {
        $this->assertTrue(class_exists('RateLimiter'),
            'RateLimiter alias يجب أن يكون موجوداً');
    }

    public function test_gate_alias_resolves(): void
    {
        $this->assertTrue(class_exists('Gate'),
            'Gate alias يجب أن يكون موجوداً');
    }

    public function test_tenant_alias_resolves(): void
    {
        $this->assertTrue(class_exists('Tenant'),
            'Tenant alias يجب أن يكون موجوداً');
    }

    // ── Alias functionality ────────────────────────

    public function test_security_sanitize_works_via_alias(): void
    {
        // يتحقق أن الـ method تعمل عبر الـ alias
        $result = \Security::sanitizeString('<b>test</b>hello', 50);
        $this->assertIsString($result);
        $this->assertStringContainsString('hello', $result);
    }

    public function test_validator_email_works_via_alias(): void
    {
        $this->assertTrue(\Validator::isEmail('valid@test.com'));
        $this->assertFalse(\Validator::isEmail('invalid'));
    }

    public function test_fqcn_and_alias_are_same_instance(): void
    {
        // Verify alias identity without opening a PostgreSQL connection.
        $aliasClass = new \ReflectionClass('Database');
        $fqcnClass  = new \ReflectionClass(\Ruya\Core\Database::class);
        $this->assertSame($fqcnClass->getName(), $aliasClass->getName(),
            'Alias و FQCN يجب أن يُعيدا نفس الـ Singleton instance');
    }
}
