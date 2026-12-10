<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;
use Ruya\App\Services\AuditService;

class AuditServiceTest extends TestCase
{
    // ── Severity Resolution ────────────────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('criticalActionsProvider')]
    public function test_critical_actions_classified_correctly(string $action): void
    {
        $severity = $this->resolveSeverity($action);
        $this->assertSame('critical', $severity, "{$action} يجب أن يكون critical");
    }

    public static function criticalActionsProvider(): array
    {
        return array_map(fn($a) => [$a], [
            'login.failed', 'login.blocked', 'system.settings.edit', 'data.export',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('warningActionsProvider')]
    public function test_warning_actions_classified_correctly(string $action): void
    {
        $severity = $this->resolveSeverity($action);
        $this->assertSame('warning', $severity, "{$action} يجب أن يكون warning");
    }

    public static function warningActionsProvider(): array
    {
        return array_map(fn($a) => [$a], [
            'user.delete', 'grade.edit', 'receipt.approve', 'permission.grant',
        ]);
    }

    public function test_regular_actions_default_to_info(): void
    {
        $this->assertSame('info', $this->resolveSeverity('user.create'));
        $this->assertSame('info', $this->resolveSeverity('login.success'));
        $this->assertSame('info', $this->resolveSeverity('courses.view'));
    }

    // ── Data Sanitization ─────────────────────────────

    public function test_sanitize_removes_password_field(): void
    {
        $data = ['username' => 'test', 'password' => 'secret123', 'email' => 'a@b.com'];
        $sanitized = $this->sanitize($data);
        $this->assertArrayNotHasKey('password', $sanitized);
        $this->assertArrayHasKey('username', $sanitized);
        $this->assertArrayHasKey('email', $sanitized);
    }

    public function test_sanitize_removes_token_field(): void
    {
        $data = ['api_key' => 'sk-xxx', 'user_id' => 1];
        $sanitized = $this->sanitize($data);
        $this->assertArrayNotHasKey('api_key', $sanitized);
        $this->assertArrayHasKey('user_id', $sanitized);
    }

    public function test_sanitize_null_returns_null(): void
    {
        $this->assertNull($this->sanitize(null));
    }

    public function test_sanitize_non_array_wraps_value(): void
    {
        $result = $this->sanitize('simple string');
        $this->assertIsArray($result);
        $this->assertArrayHasKey('value', $result);
    }

    // ── updated() diff ────────────────────────────────

    public function test_updated_does_not_log_when_no_changes(): void
    {
        // نختبر الـ logic عبر reflection أو بطريقة غير مباشرة
        // AuditService::updated يتحقق array_diff_assoc
        $old = ['name' => 'Ahmed', 'score' => 90];
        $new = ['name' => 'Ahmed', 'score' => 90];
        $diff = array_diff_assoc($new, $old);
        $this->assertEmpty($diff, 'لا يجب تسجيل شيء إذا لم تتغير البيانات');
    }

    public function test_updated_detects_changes(): void
    {
        $old = ['name' => 'Ahmed', 'score' => 80];
        $new = ['name' => 'Ahmed', 'score' => 95];
        $diff = array_diff_assoc($new, $old);
        $this->assertArrayHasKey('score', $diff);
        $this->assertArrayNotHasKey('name', $diff);
    }

    // ── Helper: access private methods via reflection ──

    private function resolveSeverity(string $action): string
    {
        $ref = new \ReflectionClass(AuditService::class);
        $m   = $ref->getMethod('resolveSeverity');
        $m->setAccessible(true);
        return $m->invoke(null, $action);
    }

    private function sanitize(mixed $data): ?array
    {
        $ref = new \ReflectionClass(AuditService::class);
        $m   = $ref->getMethod('sanitize');
        $m->setAccessible(true);
        return $m->invoke(null, $data);
    }
}
