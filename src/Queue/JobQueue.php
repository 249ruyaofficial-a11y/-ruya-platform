<?php
namespace Ruya\Queue;

use Ruya\Tenant\TenantContext;

/**
 * JobQueue — Redis (LPUSH/BRPOP) primary, DB fallback
 *
 * Priority queues: high | default | low
 * Redis keys:  ruya:queue:high  |  ruya:queue:default  |  ruya:queue:low
 * DB fallback: job_queue table (migration 014)
 */
class JobQueue
{
    private const QUEUES   = ['high', 'default', 'low'];
    private const MAX_ATTEMPTS = 3;
    private const PREFIX   = 'ruya:queue:';
    private const ALLOWED_JOB_CLASSES = [
        \Ruya\Mail\Jobs\BroadcastNotificationJob::class,
        \Ruya\Mail\Jobs\SendEmailJob::class,
        \Ruya\Mail\Jobs\SendNotificationJob::class,
        \Ruya\Queue\Jobs\RefreshMaterializedViewsJob::class,
        \Ruya\Queue\Jobs\RecordUsageJob::class,
    ];

    private static ?self    $instance     = null;
    private static ?\Redis  $redis        = null;
    private static bool     $redisChecked = false;

    private function __construct() {}

    public static function getInstance(): self
    {
        if (self::$instance === null) self::$instance = new self();
        return self::$instance;
    }

    // ════════════════════════════════════════════
    // Public API
    // ════════════════════════════════════════════

    /**
     * Push a job — choose queue: high | default | low
     */
    public static function push(
        string $jobClass,
        array  $payload      = [],
        string $queue        = 'default',
        int    $delaySeconds = 0
    ): bool {
        $queue  = in_array($queue, self::QUEUES) ? $queue : 'default';
        // PHASE 2 FIX: تضمين institution_id في كل Job
        $payload = TenantContext::forJob($payload);
        $job    = [
            'id'        => self::generateId(),
            'class'     => $jobClass,
            'payload'   => $payload,
            'queue'     => $queue,
            'attempts'  => 0,
            'run_at'    => time() + $delaySeconds,
            'created_at'=> time(),
        ];

        if ($delaySeconds > 0) {
            return self::pushDelayed($job, $delaySeconds);
        }

        $redis = self::getRedis();
        if ($redis) {
            return self::redisPush($job, $queue);
        }
        return self::dbPush($job);
    }

    /**
     * Shorthand — push to default queue immediately
     */
    public static function dispatch(string $class, array $payload = [], string $queue = 'default'): bool
    {
        // PHASE 2 FIX: حقن institution_id تلقائياً في كل Job payload
        $payload = TenantContext::forJob($payload);
        return self::push($class, $payload, $queue, 0);
    }

    /**
     * Pop next job for processing (called by worker)
     */
    public static function pop(string $queue = 'default', int $timeout = 0): ?array
    {
        $redis = self::getRedis();
        if ($redis) {
            return self::redisPop($queue, $timeout);
        }
        return self::dbPop($queue);
    }

    /**
     * Pop from multiple queues with priority (high → default → low)
     */
    public static function popWithPriority(int $timeout = 2): ?array
    {
        $redis = self::getRedis();
        if ($redis) {
            // BRPOP blocks and checks queues left-to-right (priority order)
            $keys = array_map(fn($q) => self::PREFIX . $q, self::QUEUES);
            $result = $redis->brPop($keys, $timeout);
            if (!$result) return null;
            return json_decode($result[1], true);
        }
        // DB fallback — ordered by priority column
        return self::dbPopPriority();
    }

    /**
     * Process a job (called by worker after pop)
     */
    public static function process(array $job): bool
    {
        $class    = is_string($job['class'] ?? null) ? $job['class'] : '';
        $payload  = is_array($job['payload'] ?? null) ? $job['payload'] : [];
        $jobId    = $job['id']    ?? null;
        $attempts = (int)($job['attempts'] ?? 0) + 1;

        self::markProcessing($jobId);

        try {
            if (!in_array($class, self::ALLOWED_JOB_CLASSES, true)) {
                throw new \RuntimeException('Job class is not in the execution allowlist');
            }
            if (!class_exists($class)) {
                // Try autoloading from Jobs directory
                $file = dirname(__DIR__) . '/Queue/Jobs/' . self::class_basename($class) . '.php';
                if (file_exists($file)) require_once $file;
                if (!class_exists($class)) throw new \RuntimeException("Job class not found: {$class}");
            }

            $instance = new $class();
            $db = \Database::getInstance();
            $tenantId = isset($payload['institution_id']) ? (int)$payload['institution_id'] : 0;
            if ($tenantId > 0 && ($payload['_tenant_scope'] ?? null) === 'global') {
                throw new \RuntimeException('Queued job contains conflicting tenant scope markers');
            }
            if ($class === \Ruya\Queue\Jobs\RefreshMaterializedViewsJob::class
                && ($payload['_tenant_scope'] ?? null) !== 'global') {
                throw new \RuntimeException('Materialized view refresh requires explicit global scope');
            }

            if ($tenantId > 0) {
                TenantContext::as($tenantId, static function () use ($instance, $payload, $db): void {
                    $instance->handle($payload, $db);
                });
            } elseif (($payload['_tenant_scope'] ?? null) === 'global') {
                TenantContext::withoutScope(static function () use ($instance, $payload, $db): void {
                    $instance->handle($payload, $db);
                });
            } else {
                throw new \RuntimeException('Queued job has no valid tenant scope; refusing execution');
            }

            self::markDone($jobId);
            \Logger::info("Job done: {$class}", ['id' => $jobId]);
            return true;

        } catch (\Throwable $e) {
            \Logger::error("Job failed: {$class}", [
                'id'    => $jobId,
                'error' => $e->getMessage(),
                'attempt' => $attempts,
            ]);

            if ($attempts >= self::MAX_ATTEMPTS) {
                self::markFailed($jobId, $e->getMessage());
            } else {
                $backoff = min((int)pow(2, $attempts) * 60, 3600);
                $job['attempts'] = $attempts;
                $job['error']    = $e->getMessage();
                self::retry($job, $backoff);
            }
            return false;
        }
    }

    /**
     * Queue stats — for dashboard/health
     */
    public static function stats(): array
    {
        $redis = self::getRedis();
        if ($redis) {
            $stats = ['driver' => 'redis'];
            foreach (self::QUEUES as $q) {
                $stats[$q] = (int)$redis->lLen(self::PREFIX . $q);
            }
            return $stats;
        }
        $db  = \Database::getInstance();
        $row = $db->fetchOne(
            "SELECT
             COUNT(*) FILTER (WHERE status='pending')    AS pending,
             COUNT(*) FILTER (WHERE status='processing') AS processing,
             COUNT(*) FILTER (WHERE status='failed')     AS failed,
             COUNT(*) FILTER (WHERE status='done')       AS done
             FROM job_queue WHERE created_at > NOW() - INTERVAL '24 hours'"
        );
        return array_merge(['driver' => 'database'], $row ?? []);
    }

    // ════════════════════════════════════════════
    // Redis helpers
    // ════════════════════════════════════════════

    private static function getRedis(): ?\Redis
    {
        if (self::$redisChecked) return self::$redis;
        self::$redisChecked = true;

        if (!extension_loaded('redis')) return null;

        $host = $_ENV['REDIS_HOST'] ?? getenv('REDIS_HOST') ?: '127.0.0.1';
        $port = (int)($_ENV['REDIS_PORT'] ?? getenv('REDIS_PORT') ?: 6379);
        $pass = $_ENV['REDIS_PASSWORD'] ?? getenv('REDIS_PASSWORD') ?: '';

        try {
            $r = new \Redis();
            if (!$r->connect($host, $port, 2.0)) return null;
            if ($pass && !$r->auth($pass)) return null;
            self::$redis = $r;
            return $r;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function redisPush(array $job, string $queue): bool
    {
        $result = self::$redis->lPush(self::PREFIX . $queue, json_encode($job, JSON_UNESCAPED_UNICODE));
        return $result !== false;
    }

    private static function redisPop(string $queue, int $timeout): ?array
    {
        $data = $timeout > 0
            ? self::$redis->brPop([self::PREFIX . $queue], $timeout)
            : self::$redis->rPop(self::PREFIX . $queue);

        if (!$data) return null;
        $raw = is_array($data) ? $data[1] : $data;
        return json_decode($raw, true) ?: null;
    }

    private static function pushDelayed(array $job, int $delay): bool
    {
        // Delayed jobs → Redis sorted set (score = run_at timestamp)
        $redis = self::getRedis();
        if ($redis) {
            $result = $redis->zAdd(
                self::PREFIX . 'delayed',
                $job['run_at'],
                json_encode($job, JSON_UNESCAPED_UNICODE)
            );
            return $result !== false;
        }
        // DB fallback
        return self::dbPush($job);
    }

    /**
     * Move due delayed jobs to their queues — call from worker loop
     */
    public static function promoteDelayed(): int
    {
        $redis = self::getRedis();
        if (!$redis) return 0;

        $due = $redis->zRangeByScore(self::PREFIX . 'delayed', '-inf', (string)time());
        if (!$due) return 0;

        $count = 0;
        foreach ($due as $raw) {
            $job = json_decode($raw, true);
            if (!$job) continue;
            $redis->zRem(self::PREFIX . 'delayed', $raw);
            self::redisPush($job, $job['queue'] ?? 'default');
            $count++;
        }
        return $count;
    }

    // ════════════════════════════════════════════
    // DB fallback helpers
    // ════════════════════════════════════════════

    private static function dbPush(array $job): bool
    {
        $db = \Database::getInstance();
        return (bool)$db->query(
            "INSERT INTO job_queue (job_class, payload, queue, institution_id, status, run_at, created_at)
             VALUES (?, ?::jsonb, ?, ?, 'pending', to_timestamp(?), NOW())",
            'sssii',
            $job['class'],
            json_encode($job['payload'], JSON_UNESCAPED_UNICODE),
            $job['queue'],
            isset($job['payload']['institution_id']) ? (int)$job['payload']['institution_id'] : null,
            $job['run_at']
        );
    }

    private static function dbPop(string $queue): ?array
    {
        $db  = \Database::getInstance();
        $row = $db->fetchOne(
            "UPDATE job_queue SET status='processing', started_at=NOW()
             WHERE id = (
                 SELECT id FROM job_queue
                 WHERE status='pending' AND queue=? AND run_at <= NOW()
                 ORDER BY run_at ASC LIMIT 1 FOR UPDATE SKIP LOCKED
             )
             RETURNING *",
            's', $queue
        );
        if (!$row) return null;
        return [
            'id'      => $row['id'],
            'class'   => $row['job_class'],
            'payload' => json_decode($row['payload'], true),
            'queue'   => $row['queue'],
            'attempts'=> $row['attempts'],
        ];
    }

    private static function dbPopPriority(): ?array
    {
        foreach (self::QUEUES as $q) {
            $job = self::dbPop($q);
            if ($job) return $job;
        }
        return null;
    }

    // ════════════════════════════════════════════
    // Job status tracking
    // ════════════════════════════════════════════

    private static function markProcessing(?string $id): void
    {
        if (!$id || !is_numeric($id)) return;
        \Database::getInstance()->query(
            "UPDATE job_queue SET status='processing', started_at=NOW() WHERE id=?", 'i', (int)$id
        );
    }

    private static function markDone(?string $id): void
    {
        if (!$id || !is_numeric($id)) return;
        \Database::getInstance()->query(
            "UPDATE job_queue SET status='done', finished_at=NOW() WHERE id=?", 'i', (int)$id
        );
    }

    private static function markFailed(?string $id, string $error): void
    {
        if (!$id || !is_numeric($id)) return;
        \Database::getInstance()->query(
            "UPDATE job_queue SET status='failed', error=?, finished_at=NOW() WHERE id=?",
            'si', $error, (int)$id
        );
    }

    private static function retry(array $job, int $backoffSecs): void
    {
        $redis = self::getRedis();
        $job['run_at'] = time() + $backoffSecs;

        if ($redis) {
            $redis->zAdd(self::PREFIX . 'delayed', $job['run_at'], json_encode($job, JSON_UNESCAPED_UNICODE));
        } else {
            \Database::getInstance()->query(
                "UPDATE job_queue SET status='pending', attempts=?, error=?,
                 run_at=NOW() + make_interval(secs => ?) WHERE id=?",
                'isii', $job['attempts'], $job['error'], $backoffSecs, (int)$job['id']
            );
        }
    }

    private static function generateId(): string
    {
        return sprintf('%s_%s', time(), bin2hex(random_bytes(6)));
    }

    private static function class_basename(string $class): string
    {
        return basename(str_replace('\\', '/', $class));
    }
}
