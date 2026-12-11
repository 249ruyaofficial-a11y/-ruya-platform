<?php
namespace Ruya\Cache;

/**
 * CacheManager — Redis (primary) → APCu → File → Memory fallback.
 */
class CacheManager
{
    private const KEY_PREFIX = 'ruya:';
    private static ?self $instance = null;
    private array $memory = [];
    private string $driver;
    private string $cacheDir;
    private ?\Redis $redis = null;

    private function __construct()
    {
        $this->cacheDir = (defined('RUYA_ROOT') ? RUYA_ROOT : dirname(__DIR__, 2))
            . '/storage/cache/';

        if (extension_loaded('redis') && $this->connectRedis()) {
            $this->driver = 'redis';
        } elseif (extension_loaded('apcu') && apcu_enabled()) {
            $this->driver = 'apcu';
        } else {
            @mkdir($this->cacheDir, 0750, true);
            $this->driver = is_writable($this->cacheDir) ? 'file' : 'memory';
        }
    }

    private function connectRedis(): bool
    {
        $host = $_ENV['REDIS_HOST'] ?? getenv('REDIS_HOST') ?: '127.0.0.1';
        $port = (int)($_ENV['REDIS_PORT'] ?? getenv('REDIS_PORT') ?: 6379);
        $pass = $_ENV['REDIS_PASSWORD'] ?? getenv('REDIS_PASSWORD') ?: '';

        try {
            $redis = new \Redis();
            if (!$redis->connect($host, $port, 2.0)) return false;
            if ($pass !== '' && !$redis->auth($pass)) return false;
            $redis->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_PHP);
            $redis->setOption(\Redis::OPT_PREFIX, 'ruya:');
            $this->redis = $redis;
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) self::$instance = new self();
        return self::$instance;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $k = $this->k($key);
        if (array_key_exists($k, $this->memory)) {
            $item = $this->memory[$k];
            if ($item['ttl'] === 0 || $item['exp'] > time()) return $item['val'];
            unset($this->memory[$k]);
        }

        return match ($this->driver) {
            'redis' => $this->redisGet($k, $default),
            'apcu' => $this->apcGet($k, $default),
            'file' => $this->fGet($k, $default),
            default => $default,
        };
    }

    public function set(string $key, mixed $value, int $ttl = 300): bool
    {
        $k = $this->k($key);
        $ttl = max(0, $ttl);
        $this->memory[$k] = ['val' => $value, 'ttl' => $ttl, 'exp' => $ttl > 0 ? time() + $ttl : 0];

        return match ($this->driver) {
            'redis' => $ttl > 0 ? $this->redis->setex($k, $ttl, $value) : $this->redis->set($k, $value),
            'apcu' => apcu_store($this->apcuKey($k), $value, $ttl),
            'file' => $this->fSet($k, $value, $ttl),
            default => true,
        };
    }

    public function remember(string $key, int $ttl, callable $cb): mixed
    {
        $value = $this->get($key);
        if ($value !== null) return $value;
        $value = $cb();
        $this->set($key, $value, $ttl);
        return $value;
    }

    public function forget(string $key): void
    {
        $k = $this->k($key);
        unset($this->memory[$k]);
        match ($this->driver) {
            'redis' => $this->redis->del($k),
            'apcu' => apcu_delete($this->apcuKey($k)),
            'file' => @unlink($this->fp($k)),
            default => null,
        };
    }

    public function flush(): void
    {
        $this->memory = [];
        match ($this->driver) {
            'redis' => $this->redisFlushNamespace(),
            'apcu' => $this->apcuFlushNamespace(),
            'file' => array_map('unlink', glob($this->cacheDir . '*.cache') ?: []),
            default => null,
        };
    }

    /** Increment a counter; Redis updates are atomic. */
    public function increment(string $key, int $by = 1, int $ttl = 300): int
    {
        $k = $this->k($key);

        if ($this->driver === 'redis') {
            // phpredis SERIALIZER_PHP stores integers as "i:<number>;".
            // Lua keeps the read/modify/write operation atomic.
            $script = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
local current = 0
if raw then
    local decoded = string.match(raw, '^i:(%-?%d+);$')
    if not decoded then
        return redis.error_reply('Cache counter is not a serialized integer')
    end
    current = tonumber(decoded)
end
local next_value = current + tonumber(ARGV[1])
redis.call('SET', KEYS[1], 'i:' .. next_value .. ';')
if not raw and tonumber(ARGV[2]) > 0 then
    redis.call('EXPIRE', KEYS[1], tonumber(ARGV[2]))
end
return next_value
LUA;
            $nextValue = (int)$this->redis->eval($script, [$k, $by, max(0, $ttl)], 1);
            // set() also maintains a process-local memory entry. Invalidate it
            // after the atomic Redis update so the next get() reads the new value.
            unset($this->memory[$k]);
            return $nextValue;
        }

        $current = (int)$this->get($key, 0);
        $next = $current + $by;
        $this->set($key, $next, $ttl);
        return $next;
    }

    public function tags(array $tags): TaggedCache
    {
        return new TaggedCache($this, $tags);
    }

    public function getDriver(): string
    {
        return $this->driver;
    }

    public function ping(): bool
    {
        if ($this->driver !== 'redis') return true;
        try {
            $result = $this->redis->ping();
            return $result === '+PONG' || $result === true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function redisGet(string $key, mixed $default): mixed
    {
        try {
            $value = $this->redis->get($key);
            return $value !== false ? $value : $default;
        } catch (\Throwable) {
            return $default;
        }
    }

    private function apcuKey(string $key): string
    {
        return self::KEY_PREFIX . $key;
    }

    /** Delete only Redis keys owned by this application namespace. */
    private function redisFlushNamespace(): void
    {
        $cursor = '0';
        do {
            $scan = $this->redis->rawCommand('SCAN', $cursor, 'MATCH', self::KEY_PREFIX . '*', 'COUNT', '500');
            if (!is_array($scan) || count($scan) !== 2 || !is_array($scan[1])) {
                throw new \RuntimeException('Unable to scan Ruya Redis cache namespace safely.');
            }
            $cursor = (string)$scan[0];
            foreach ($scan[1] as $redisKey) {
                $redisKey = (string)$redisKey;
                if (str_starts_with($redisKey, self::KEY_PREFIX)) {
                    $this->redis->rawCommand('DEL', $redisKey);
                }
            }
        } while ($cursor !== '0');
    }

    /** Delete only APCu keys owned by this application namespace. */
    private function apcuFlushNamespace(): void
    {
        $info = apcu_cache_info(false);
        foreach (($info['cache_list'] ?? []) as $entry) {
            $key = $entry['info'] ?? '';
            if (is_string($key) && str_starts_with($key, self::KEY_PREFIX)) {
                apcu_delete($key);
            }
        }
    }

    private function apcGet(string $key, mixed $default): mixed
    {
        $value = apcu_fetch($this->apcuKey($key), $success);
        return $success ? $value : $default;
    }

    private function fGet(string $key, mixed $default): mixed
    {
        $file = $this->fp($key);
        if (!is_file($file)) return $default;

        $raw = file_get_contents($file);
        if ($raw === false) return $default;

        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            @unlink($file);
            return $default;
        }

        if (!is_array($data) || !array_key_exists('val', $data) || !isset($data['exp'])) {
            @unlink($file);
            return $default;
        }
        if ($data['exp'] > 0 && $data['exp'] < time()) {
            @unlink($file);
            return $default;
        }
        return $data['val'];
    }

    private function fSet(string $key, mixed $value, int $ttl): bool
    {
        if (is_object($value)) {
            throw new \InvalidArgumentException(
                'CacheManager file driver: objects are not supported. Use scalar or array values.'
            );
        }

        $payload = json_encode(
            ['val' => $value, 'exp' => $ttl > 0 ? time() + $ttl : 0],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        );
        return file_put_contents($this->fp($key), $payload, LOCK_EX) !== false;
    }

    private function fp(string $key): string
    {
        return $this->cacheDir . md5($key) . '.cache';
    }

    private function k(string $key): string
    {
        return preg_replace('/[^a-z0-9:_\-]/i', '_', $key);
    }
}

/** Tagged cache for group invalidation. */
class TaggedCache
{
    public function __construct(
        private CacheManager $cache,
        private array $tags
    ) {}

    private function tagKey(string $tag): string
    {
        return 'tag:' . $tag;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->cache->get($this->taggedKey($key), $default);
    }

    public function set(string $key, mixed $value, int $ttl = 300): bool
    {
        return $this->cache->set($this->taggedKey($key), $value, $ttl);
    }

    public function flush(): void
    {
        foreach ($this->tags as $tag) {
            $this->cache->increment($this->tagKey($tag), 1, 86400 * 7);
        }
    }

    private function taggedKey(string $key): string
    {
        $versions = array_map(
            fn($tag) => $this->cache->get($this->tagKey($tag), 1),
            $this->tags
        );
        return implode('|', $this->tags) . ':' . implode(':', $versions) . ':' . $key;
    }
}
