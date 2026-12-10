<?php
namespace Ruya\Tests\Feature;

use Ruya\Tests\Support\TestCase;

/**
 * ApiRoutesTest — يتحقق أن كل API endpoints موجودة ومعرَّفة في routes
 */
class ApiRoutesTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\DataProvider('apiEndpointsProvider')]
    public function test_api_endpoint_file_exists(string $path): void
    {
        $this->assertFileExists(RUYA_ROOT . $path,
            "API endpoint مفقود: {$path}");
    }

    public static function apiEndpointsProvider(): array
    {
        return [
            // Core API
            ['/api/v1/api_bootstrap.php'],
            ['/api/v1/health.php'],
            ['/api/v1/metrics.php'],
            ['/api/v1/search.php'],
            // Auth
            ['/api/v1/auth/login.php'],
            // CRUD
            ['/api/v1/users/index.php'],
            ['/api/v1/courses/index.php'],
            ['/api/v1/grades/index.php'],
            ['/api/v1/notifications/index.php'],
            // New phases
            ['/api/v1/rbac/index.php'],
            ['/api/v1/audit-logs/index.php'],
            ['/api/v1/backups/index.php'],
            ['/api/v1/files/serve.php'],
            // Webhooks
            ['/api/webhooks/stripe.php'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routesMappingProvider')]
    public function test_routes_file_contains_mapping(string $pattern): void
    {
        $routes = file_get_contents(RUYA_ROOT . '/src/Router/routes.php');
        $this->assertStringContainsString($pattern, $routes,
            "routes.php يجب أن يحتوي على: {$pattern}");
    }

    public static function routesMappingProvider(): array
    {
        return [
            ['rbac'],
            ['audit-logs'],
            ['backups'],
            ['metrics'],
            ['health'],
            ['files/serve'],
            ['webhooks/stripe'],
        ];
    }

    public function test_no_legacy_require_in_routes(): void
    {
        $routes = file_get_contents(RUYA_ROOT . '/src/Router/routes.php');
        $this->assertStringNotContainsString(
            'admin_page.php', $routes,
            'routes.php يجب ألا يُشير للملفات القديمة'
        );
        $this->assertStringNotContainsString('teacher_page.php', $routes);
        $this->assertStringNotContainsString('student_page.php', $routes);
    }
}
