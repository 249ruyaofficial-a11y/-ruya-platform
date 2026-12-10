<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;
use Ruya\Http\ApiResponse;

/**
 * Tests for ApiResponse envelope format
 * Uses output buffering to capture JSON without sending headers
 */
class ApiResponseTest extends TestCase
{
    private function capture(string $method, array $arguments = []): array
    {
        // ApiResponse deliberately terminates the HTTP request with exit().
        // Exercise it in a child PHP process so the PHPUnit runner survives.
        $autoload = RUYA_ROOT . '/vendor/autoload.php';
        $encoded  = base64_encode(serialize($arguments));
        $methodLiteral = base64_encode($method);
        $autoloadLiteral = var_export($autoload, true);
        $script = "require {$autoloadLiteral}; call_user_func_array([\\Ruya\\Http\\ApiResponse::class, base64_decode('{$methodLiteral}')], unserialize(base64_decode('{$encoded}')));";

        $process = proc_open(
            [PHP_BINARY, '-r', $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            RUYA_ROOT
        );
        $this->assertIsResource($process, 'Unable to start isolated ApiResponse process');
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error  = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $this->assertSame(0, $exitCode, 'ApiResponse child process failed: ' . $error);
        $decoded = json_decode($output ?: '{}', true);
        $this->assertIsArray($decoded, 'ApiResponse did not emit valid JSON: ' . $output);
        return $decoded;
    }
    public function test_ok_has_correct_envelope(): void
    {
        $data = $this->capture('ok', [['id' => 1]]);
        $this->assertTrue($data['success'] ?? false);
        $this->assertSame(['id' => 1], $data['data'] ?? null);
        $this->assertArrayHasKey('meta', $data);
        $this->assertArrayHasKey('timestamp', $data['meta']);
        $this->assertArrayHasKey('version', $data['meta']);
    }

    public function test_ok_includes_message_when_set(): void
    {
        $data = $this->capture('ok', [null, 'تم بنجاح']);
        $this->assertSame('تم بنجاح', $data['message'] ?? '');
    }

    public function test_error_has_correct_envelope(): void
    {
        $data = $this->capture('error', [422, 'خطأ في البيانات']);
        $this->assertFalse($data['success'] ?? true);
        $this->assertSame(422, $data['code'] ?? 0);
        $this->assertSame('خطأ في البيانات', $data['error'] ?? '');
    }

    public function test_validation_includes_errors_array(): void
    {
        $errors = ['email' => ['البريد مطلوب']];
        $data   = $this->capture('validation', [$errors]);
        $this->assertFalse($data['success'] ?? true);
        $this->assertSame(422, $data['code'] ?? 0);
        $this->assertArrayHasKey('errors', $data);
    }

    public function test_paginated_has_pagination_meta(): void
    {
        $data = $this->capture('paginated', [[['id' => 1]], 100, 1, 20]);
        $this->assertTrue($data['success'] ?? false);
        $this->assertArrayHasKey('pagination', $data['meta'] ?? []);
        $pg = $data['meta']['pagination'];
        $this->assertSame(100, $pg['total']);
        $this->assertSame(20,  $pg['per_page']);
        $this->assertSame(1,   $pg['current_page']);
        $this->assertSame(5,   $pg['last_page']);
        $this->assertTrue($pg['has_next']);
        $this->assertFalse($pg['has_prev']);
    }

    public function test_paginated_last_page_has_no_next(): void
    {
        $data = $this->capture('paginated', [[], 20, 2, 10]);
        $pg = $data['meta']['pagination'];
        $this->assertFalse($pg['has_next']);
        $this->assertTrue($pg['has_prev']);
    }

    public function test_unauthorized_has_code_401(): void
    {
        $data = $this->capture('unauthorized');
        $this->assertSame(401, $data['code'] ?? 0);
        $this->assertFalse($data['success'] ?? true);
    }

    public function test_forbidden_has_code_403(): void
    {
        $data = $this->capture('forbidden');
        $this->assertSame(403, $data['code'] ?? 0);
    }

    public function test_not_found_has_code_404(): void
    {
        $data = $this->capture('notFound');
        $this->assertSame(404, $data['code'] ?? 0);
    }

    public function test_too_many_requests_has_code_429(): void
    {
        $data = $this->capture('tooManyRequests', [30]);
        $this->assertSame(429, $data['code'] ?? 0);
    }

    public function test_server_error_has_code_500(): void
    {
        $data = $this->capture('serverError');
        $this->assertSame(500, $data['code'] ?? 0);
    }

    public function test_meta_version_is_v1(): void
    {
        $data = $this->capture('ok', [null]);
        $this->assertSame('v1', $data['meta']['version'] ?? '');
    }

    public function test_meta_timestamp_is_iso8601(): void
    {
        $data = $this->capture('ok', [null]);
        $ts   = $data['meta']['timestamp'] ?? '';
        $this->assertNotEmpty($ts);
        $this->assertNotFalse(\DateTime::createFromFormat(\DateTime::ISO8601, $ts)
            ?: \DateTime::createFromFormat('Y-m-d\TH:i:sP', $ts)
            ?: \DateTime::createFromFormat('Y-m-d\TH:i:s+', $ts));
    }
}
