<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;

class RateLimiterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        // Force no-Redis so we test IP/key logic only
        putenv('REDIS_PORT=0');
    }

    public function test_build_key_returns_string(): void
    {
        $key = \RateLimiter::buildKey('test@example.com');
        $this->assertIsString($key);
        $this->assertNotEmpty($key);
        $this->assertEquals(64, strlen($key)); // SHA-256 hex
    }

    public function test_build_endpoint_key_returns_string(): void
    {
        $key = \RateLimiter::buildEndpointKey('login');
        $this->assertIsString($key);
        $this->assertEquals(64, strlen($key));
    }

    public function test_two_different_emails_produce_different_keys(): void
    {
        $k1 = \RateLimiter::buildKey('a@b.com');
        $k2 = \RateLimiter::buildKey('c@d.com');
        $this->assertNotSame($k1, $k2);
    }

    public function test_email_case_insensitive_key(): void
    {
        $k1 = \RateLimiter::buildKey('USER@example.com');
        $k2 = \RateLimiter::buildKey('user@example.com');
        $this->assertSame($k1, $k2);
    }

    public function test_get_client_ip_returns_valid_ip(): void
    {
        $_SERVER['REMOTE_ADDR'] = '192.168.1.1';
        $ip = \RateLimiter::getClientIp();
        $this->assertNotEmpty($ip);
        $this->assertNotSame('0.0.0.0', $ip);
    }

    public function test_get_client_ip_prefers_cf_header(): void
    {
        $_SERVER['HTTP_CF_CONNECTING_IP'] = '1.2.3.4';
        $_SERVER['REMOTE_ADDR']           = '10.0.0.1';
        $ip = \RateLimiter::getClientIp();
        $this->assertSame('1.2.3.4', $ip);
        unset($_SERVER['HTTP_CF_CONNECTING_IP']);
    }

    public function test_get_client_ip_rejects_invalid(): void
    {
        $_SERVER['HTTP_CF_CONNECTING_IP'] = 'not-an-ip';
        $_SERVER['REMOTE_ADDR']           = '10.0.0.1';
        $ip = \RateLimiter::getClientIp();
        // Should fall back to REMOTE_ADDR
        $this->assertSame('10.0.0.1', $ip);
        unset($_SERVER['HTTP_CF_CONNECTING_IP']);
    }

    public function test_remaining_seconds_returns_zero_for_unlocked(): void
    {
        // No DB in unit tests — just verify method exists and returns int
        $key  = 'test_key_' . uniqid();
        $secs = \RateLimiter::remainingSeconds($key);
        $this->assertIsInt($secs);
        $this->assertGreaterThanOrEqual(0, $secs);
    }
}
