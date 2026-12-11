<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;
use Ruya\Cache\CacheManager;

class CacheManagerTest extends TestCase
{
    private CacheManager $cache;

    protected function setUp(): void
    {
        parent::setUp();
        // Use the CI Redis service when available; CacheManager falls back
        // to APCu, file, or memory automatically in local environments.
        $_ENV['REDIS_HOST'] = '127.0.0.1';
        $_ENV['REDIS_PORT'] = '6379';
        $this->cache = CacheManager::getInstance();
    }

    public function test_set_and_get(): void
    {
        $this->cache->set('test_key', 'test_value', 60);
        $result = $this->cache->get('test_key');
        $this->assertSame('test_value', $result);
    }

    public function test_get_returns_default_for_missing_key(): void
    {
        $result = $this->cache->get('nonexistent_' . uniqid(), 'default');
        $this->assertSame('default', $result);
    }

    public function test_set_array_value(): void
    {
        $data = ['id' => 1, 'name' => 'test'];
        $this->cache->set('array_test', $data, 60);
        $result = $this->cache->get('array_test');
        $this->assertIsArray($result);
        $this->assertSame(1, $result['id']);
    }

    public function test_forget_removes_key(): void
    {
        $this->cache->set('forget_key', 'value', 60);
        $this->cache->forget('forget_key');
        $this->assertNull($this->cache->get('forget_key'));
    }

    public function test_remember_executes_callback_once(): void
    {
        $calls = 0;
        $key   = 'remember_' . uniqid();

        $v1 = $this->cache->remember($key, 60, function() use (&$calls) {
            $calls++;
            return 'computed';
        });

        $v2 = $this->cache->remember($key, 60, function() use (&$calls) {
            $calls++;
            return 'computed';
        });

        $this->assertSame('computed', $v1);
        $this->assertSame('computed', $v2);
        $this->assertSame(1, $calls); // callback called only once
    }

    public function test_increment(): void
    {
        $key = 'counter_' . uniqid();
        $this->cache->set($key, 0, 60);
        $v1 = $this->cache->increment($key, 1, 60);
        $v2 = $this->cache->increment($key, 1, 60);
        $this->assertSame(1, $v1);
        $this->assertSame(1, $this->cache->get($key), 'get() must observe the incremented value');
        $this->assertSame(2, $v2);
        $this->assertSame(2, $this->cache->get($key), 'the local memory layer must not return a stale counter');
    }

    public function test_flush_clears_all(): void
    {
        $this->cache->set('flush_test_1', 'a', 60);
        $this->cache->set('flush_test_2', 'b', 60);
        $this->cache->flush();
        // After flush memory layer is also cleared
        $this->assertNull($this->cache->get('flush_test_1'));
    }

    public function test_driver_is_set(): void
    {
        $driver = $this->cache->getDriver();
        $this->assertContains($driver, ['redis', 'apcu', 'file', 'memory']);
        if (getenv('GITHUB_ACTIONS') === 'true') {
            $this->assertSame('redis', $driver, 'CI must exercise the configured Redis service');
        }
    }

    public function test_set_with_zero_ttl_keeps_value_available(): void
    {
        // TTL 0 has one consistent meaning across drivers: no expiration.
        $key = 'no_expire_' . uniqid();
        $this->assertTrue($this->cache->set($key, 'persistent', 0));
        $this->assertSame('persistent', $this->cache->get($key));
    }

    public function test_flush_never_uses_global_cache_clear_commands(): void
    {
        $source = file_get_contents(RUYA_ROOT . '/src/Cache/CacheManager.php');
        $this->assertIsString($source);
        $this->assertStringNotContainsString('flushDB(', $source);
        $this->assertStringNotContainsString('apcu_clear_cache(', $source);
        $this->assertStringContainsString("MATCH', self::KEY_PREFIX . '*'", $source);
        $this->assertStringContainsString('apcuFlushNamespace', $source);
    }
}
