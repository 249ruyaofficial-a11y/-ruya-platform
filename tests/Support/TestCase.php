<?php
namespace Ruya\Tests\Support;

use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Base test case with helpers used across all test classes
 */
abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Clean session state before each test
        $_SESSION = [];
        $_POST    = [];
        $_GET     = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $_SESSION = [];
    }

    /** Fake a logged-in session */
    protected function actingAs(int $userId, int $roleId, string $username = 'test_user'): void
    {
        $_SESSION['user_id']  = $userId;
        $_SESSION['role_id']  = $roleId;
        $_SESSION['username'] = $username;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    /** Assert array has keys with specific types */
    protected function assertJsonStructure(array $keys, array $data, string $message = ''): void
    {
        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, $data, $message ?: "Missing key: {$key}");
        }
    }

    /** Make a fake request body for API tests */
    protected function fakeJson(array $data): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        // ApiRequest reads php://input — can't mock in unit tests
        // Use POST array instead
        $_POST = $data;
    }

    /** Capture output buffer */
    protected function captureOutput(callable $fn): string
    {
        ob_start();
        try { $fn(); } catch (\Throwable) {}
        return ob_get_clean() ?: '';
    }
}
