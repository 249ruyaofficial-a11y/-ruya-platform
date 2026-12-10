<?php
namespace Ruya\Cache;

/**
 * CacheManager — Redis (primary) → APCu → File → Memory fallback
 * Redis requires: REDIS_HOST, REDIS_PORT, REDIS_PASSWORD env vars
 */
class CacheManager
{
    private static ?self $instance = null;
    private array $memory = [];
    private string $driver;
    private string $cacheDir;
    private ?\Redis $redis = null;

    private function __construct()
    {
        $this->cacheDir = (defined('RUYA_ROOT') ? RUYA_ROOT : dirname(__DIR__, 2))
            . '/storage/cache/';

        // Priority: Redis → APCu → File → Memory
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
            $r = new \Redis();
            if (!$r->connect($host, $port, 2.0)) return false; // 2s timeout
            if ($pass && !$r->auth($pass)) return false;
            $r->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_PHP);
            $r->setOption(\Redis::OPT_PREFIX, 'ruya:');
            $this->redis = $r;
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

        // In-request memory layer (fastest)
        if (isset($this->memory[$k])) {
            $i = $this->memory[$k];
            if ($i['ttl'] === 0 || $i['exp'] > time()) return $i['val'];
            unset($this->memory[$k]);
        }

        return match($this->driver) {
            'redis' => $this->redisGet($k, $default),
            'apcu'  => $this->apcGet($k, $default),
            'file'  => $this->fGet($k, $default),
            default => $default,
        };
    }

    public function set(string $key, mixed $value, int $ttl = 300): bool
    {
        $k = $this->k($key);
        $this->memory[$k] = ['val' => $value, 'ttl' => $ttl, 'exp' => time() + $ttl];

        return match($this->driver) {
            'redis' => $this->redis->setex($k, $ttl > 0 ? $ttl : 86400, $value),
            'apcu'  => apcu_store($k, $value, $ttl),
            'file'  => $this->fSet($k, $value, $ttl),
            default => true,
        };
    }

    public function remember(string $key, int $ttl, callable $cb): mixed
    {
        $v = $this->get($key);
        if ($v !== null) return $v;
        $v = $cb();
        $this->set($key, $v, $ttl);
        return $v;
    }

    public function forget(string $key): void
    {
        $k = $this->k($key);
        unset($this->memory[$k]);
        match($this->driver) {
            'redis' => $this->redis->del($k),
            'apcu'  => apcu_delete($k),
            'file'  => @unlink($this->fp($k)),
            default => null,
        };
    }

    public function flush(): void
    {
        $this->memory = [];
        match($this->driver) {
            'redis' => $this->redis->flushDB(),
            'apcu'  => apcu_clear_cache(),
            'file'  => array_map('unlink', glob($this->cacheDir . '*.cache') ?: []),
            default => null,
        };
    }

    /** Increment counter — atomic in Redis */
    public function increment(string $key, int $by = 1, int $ttl = 300): int
    {
        $k = $this->k($key);
        if ($this->driver === 'redis') {
            // Cache values use PHP serialization. Redis INCRBY cannot operate
            // directly on serialized integers, so update the counter atomically
            // with Lua while preserving the serializer-compatible representation.
            $script = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
local current = 0
if raw then
    local decoded = string.match(raw, '^i:(%-?%d+);
        $current = (int)$this->get($key, 0);
        $new = $current + $by;
        $this->set($key, $new, $ttl);
        return $new;
    }

    /** Store tags for cache invalidation groups */
    public function tags(array $tags): TaggedCache
    {
        return new TaggedCache($this, $tags);
    }

    public function getDriver(): string { return $this->driver; }

    public function ping(): bool
    {
        if ($this->driver !== 'redis') return true;
        try { return $this->redis->ping() === '+PONG' || $this->redis->ping() === true; }
        catch (\Throwable) { return false; }
    }

    // ---- Redis ----

    private function redisGet(string $k, mixed $d): mixed
    {
        try {
            $v = $this->redis->get($k);
            return $v !== false ? $v : $d;
        } catch (\Throwable) {
            return $d;
        }
    }

    // ---- APCu ----

    private function apcGet(string $k, mixed $d): mixed
    {
        $v = apcu_fetch($k, $ok);
        return $ok ? $v : $d;
    }

    // ---- File ----

    private function fGet(string $k, mixed $d): mixed
    {
        $f = $this->fp($k);
        if (!file_exists($f)) return $d;

        $raw = file_get_contents($f);
        if ($raw === false) return $d;

        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            @unlink($f);
            return $d;
        }

        if (!is_array($data) || !array_key_exists('val', $data) || !isset($data['exp'])) {
            @unlink($f);
            return $d;
        }

        if ($data['exp'] > 0 && $data['exp'] < time()) {
            @unlink($f);
            return $d;
        }

        return $data['val'];
    }

    private function fSet(string $k, mixed $v, int $ttl): bool
    {
        if (is_object($v)) {
            throw new \InvalidArgumentException(
                'CacheManager file driver: objects are not supported. Use scalar or array values.'
            );
        }

        $payload = json_encode(
            ['val' => $v, 'exp' => $ttl > 0 ? time() + $ttl : 0],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        );

        return file_put_contents($this->fp($k), $payload, LOCK_EX) !== false;
    }

    private function fp(string $k): string { return $this->cacheDir . md5($k) . '.cache'; }
    private function k(string $key): string  { return preg_replace('/[^a-z0-9:_\-]/i', '_', $key); }
}

/**
 * Tagged cache for group invalidation
 */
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
        $versions = array_map(fn($t) => $this->cache->get($this->tagKey($t), 1), $this->tags);
        return implode('|', $this->tags) . ':' . implode(':', $versions) . ':' . $key;
    }
}
) or raw
    current = tonumber(decoded) or 0
end
local next = current + tonumber(ARGV[1])
redis.call('SET', KEYS[1], 'i:' .. next .. ';')
if not raw then redis.call('EXPIRE', KEYS[1], tonumber(ARGV[2])) end
return next
LUA;
            return (int)$this->redis->eval($script, [$k, $by, max(1, $ttl)], 1);
        }
        $current = (int)$this->get($key, 0);
        $new = $current + $by;
        $this->set($key, $new, $ttl);
        return $new;
    }

    /** Store tags for cache invalidation groups */
    public function tags(array $tags): TaggedCache
    {
        return new TaggedCache($this, $tags);
    }

    public function getDriver(): string { return $this->driver; }

    public function ping(): bool
    {
        if ($this->driver !== 'redis') return true;
        try { return $this->redis->ping() === '+PONG' || $this->redis->ping() === true; }
        catch (\Throwable) { return false; }
    }

    // ---- Redis ----

    private function redisGet(string $k, mixed $d): mixed
    {
        try {
            $v = $this->redis->get($k);
            return $v !== false ? $v : $d;
        } catch (\Throwable) {
            return $d;
        }
    }

    // ---- APCu ----

    private function apcGet(string $k, mixed $d): mixed
    {
        $v = apcu_fetch($k, $ok);
        return $ok ? $v : $d;
    }

    // ---- File ----

    private function fGet(string $k, mixed $d): mixed
    {
        $f = $this->fp($k);
        if (!file_exists($f)) return $d;

        $raw = file_get_contents($f);
        if ($raw === false) return $d;

        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            @unlink($f);
            return $d;
        }

        if (!is_array($data) || !array_key_exists('val', $data) || !isset($data['exp'])) {
            @unlink($f);
            return $d;
        }

        if ($data['exp'] > 0 && $data['exp'] < time()) {
            @unlink($f);
            return $d;
        }

        return $data['val'];
    }

    private function fSet(string $k, mixed $v, int $ttl): bool
    {
        if (is_object($v)) {
            throw new \InvalidArgumentException(
                'CacheManager file driver: objects are not supported. Use scalar or array values.'
            );
        }

        $payload = json_encode(
            ['val' => $v, 'exp' => $ttl > 0 ? time() + $ttl : 0],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        );

        return file_put_contents($this->fp($k), $payload, LOCK_EX) !== false;
    }

    private function fp(string $k): string { return $this->cacheDir . md5($k) . '.cache'; }
    private function k(string $key): string  { return preg_replace('/[^a-z0-9:_\-]/i', '_', $key); }
}

/**
 * Tagged cache for group invalidation
 */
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
        $versions = array_map(fn($t) => $this->cache->get($this->tagKey($t), 1), $this->tags);
        return implode('|', $this->tags) . ':' . implode(':', $versions) . ':' . $key;
    }
}
