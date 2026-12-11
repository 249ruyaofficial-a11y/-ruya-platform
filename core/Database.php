<?php
// =====================================================
// core/Database.php — PostgreSQL via PDO (Singleton)
// Read Replica Support: SELECT → replica, WRITE → primary
// Backward-compatible public API preserved.
// =====================================================
namespace Ruya\Core;

class Database {
    private static ?Database $instance = null;

    /** Primary connection — كل WRITE operations */
    private \PDO $conn;

    /** Read replica connection — SELECT queries فقط */
    private ?\PDO $readConn  = null;
    private bool  $replicaOk = false;

    private array $cache      = [];
    private int   $queryCount = 0;

    private const SLOW_QUERY_THRESHOLD = 0.1;

    private static ?\Redis $redis = null;
    private static bool $redisChecked = false;

    private function __construct() {
        $this->conn = $this->createConnection(
            DB_HOST,
            defined('DB_PORT') ? DB_PORT : '5432',
            DB_NAME, DB_USER, DB_PASS,
            defined('DB_SSLMODE') ? DB_SSLMODE : 'prefer'
        );

        // Read Replica — اختياري (DB_READ_HOST في .env)
        $readHost = $_ENV['DB_READ_HOST'] ?? getenv('DB_READ_HOST') ?: '';
        if ($readHost) {
            try {
                $this->readConn  = $this->createConnection(
                    $readHost,
                    $_ENV['DB_READ_PORT'] ?? getenv('DB_READ_PORT') ?: '5432',
                    DB_NAME, DB_USER, DB_PASS,
                    $_ENV['DB_READ_SSLMODE'] ?? getenv('DB_READ_SSLMODE') ?: DB_SSLMODE
                );
                $this->replicaOk = true;
                Logger::info('Read replica connected', ['host' => $readHost]);
            } catch (\PDOException $e) {
                Logger::warning('Read replica unavailable — falling back to primary', [
                    'host' => $readHost, 'msg' => $e->getMessage(),
                ]);
            }
        }
    }

    private function createConnection(
        string $host, string $port, string $db,
        string $user, string $pass, string $sslmode
    ): \PDO {
        $dsn = "pgsql:host={$host};port={$port};dbname={$db};sslmode={$sslmode}";
        if ($sslmode === 'verify-full') {
            $rootCert = defined('DB_SSLROOTCERT') ? DB_SSLROOTCERT : '';
            if ($rootCert === '' || !is_readable($rootCert)) {
                throw new \RuntimeException('DB_SSLROOTCERT is required and must be readable when DB_SSLMODE=verify-full');
            }
            $dsn .= ';sslrootcert=' . $rootCert;
        }
        $options = [
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            // Use native PostgreSQL prepared statements; PgBouncer transaction
            // pooling was removed from the default stack to avoid an unpinned
            // proxy dependency and to retain server-side parameter binding.
            \PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        try {
            $pdo = new \PDO($dsn, $user, $pass, $options);
            // Whitelist timezone format to prevent injection via env var
            $tz  = defined('DB_TIMEZONE') ? DB_TIMEZONE : 'Asia/Riyadh';
            if (!preg_match('#^[A-Za-z][A-Za-z0-9_/+-]{1,50}$#', $tz)) {
                $tz = 'UTC';
            }
            $pdo->exec("SET timezone = '{$tz}'");
            return $pdo;
        } catch (\PDOException $e) {
            Logger::error('DB connection failed', [
                'host' => $host, 'db' => $db,
                'msg'  => (defined('APP_ENV') && APP_ENV !== 'production') ? $e->getMessage() : 'hidden',
            ]);
            $isApi = str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/');
            if ($isApi) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'code' => 503, 'error' => 'Service unavailable']);
            } else {
                http_response_code(503);
                $v = (defined('RUYA_ROOT') ? RUYA_ROOT : dirname(__DIR__)) . '/views/500.php';
                file_exists($v) ? require $v : print('<h2>الخدمة غير متاحة مؤقتاً.</h2>');
            }
            exit;
        }
    }

    /**
     * PHASE 6: Read-After-Write Consistency + Sticky Session Read Routing
     *
     * بعد أي كتابة (INSERT/UPDATE/DELETE) في هذا الـ request:
     * → تُوجَّه كل SELECT للـ primary لـ N ثانية لتجنب stale reads
     *
     * SELECT → primary إذا كان ضمن sticky window | replica إذا كانت متاحة
     */
    private bool  $primarySticky = false;
    private float $stickyUntil   = 0.0;
    private const STICKY_SECONDS = 5.0;

    private function selectConnection(string $sql): \PDO {
        if ($this->conn->inTransaction()) {
            return $this->conn;
        }
        $verb = strtoupper(substr(ltrim($sql), 0, 6));

        // Write operations → primary دائماً + تفعيل sticky
        if (!in_array($verb, ['SELECT', 'WITH   '], true)) {
            // PHASE 6: تفعيل sticky بعد أي write
            $this->primarySticky = true;
            $this->stickyUntil   = microtime(true) + self::STICKY_SECONDS;
            return $this->conn;
        }

        // SELECT: تحقق من sticky window
        if ($this->primarySticky) {
            if (microtime(true) < $this->stickyUntil) {
                return $this->conn; // لا تزال في الـ sticky window → primary
            }
            $this->primarySticky = false; // انتهت الـ window
        }

        // SELECT → replica إذا متاحة وخارج sticky window
        if ($this->replicaOk && $this->readConn !== null) {
            return $this->readConn;
        }

        return $this->conn;
    }

    /**
     * PHASE 6: إجبار الـ primary للـ request الحالي بالكامل.
     * للاستخدام بعد عمليات write حرجة.
     */
    public function usePrimaryForSession(): void
    {
        $this->primarySticky = true;
        $this->stickyUntil   = microtime(true) + 60.0; // دقيقة كاملة
    }

    /**
     * PHASE 5: ConnectionManager — إعادة المحاولة عند فشل الـ connection
     */
    public function ensureConnection(): void
    {
        try {
            $this->conn->query('SELECT 1');
        } catch (\PDOException $e) {
            Logger::warning('Primary connection lost — reconnecting', ['msg' => $e->getMessage()]);
            $this->conn = $this->createConnection(
                DB_HOST,
                defined('DB_PORT') ? DB_PORT : '5432',
                DB_NAME, DB_USER, DB_PASS,
                defined('DB_SSLMODE') ? DB_SSLMODE : 'prefer'
            );
        }

        if ($this->replicaOk && $this->readConn !== null) {
            try {
                $this->readConn->query('SELECT 1');
            } catch (\PDOException) {
                Logger::warning('Read replica lost — falling back to primary');
                $this->replicaOk = false;
                $this->readConn  = null;
            }
        }
    }

    /**
     * PHASE 5: MetricsCollector — إحصائيات الاستعلامات
     */
    public function getMetrics(): array
    {
        return [
            'query_count'     => $this->queryCount,
            'replica_ok'      => $this->replicaOk,
            'primary_sticky'  => $this->primarySticky,
            'sticky_remaining'=> $this->primarySticky
                ? max(0, $this->stickyUntil - microtime(true))
                : 0,
        ];
    }

        public static function getInstance(): Database {
        if (self::$instance === null) {
            self::$instance = new Database();
        }
        return self::$instance;
    }

    /**
     * إرجاع PDO connection مباشرة (للكود الذي يحتاج raw PDO).
     * اسم الدالة بقي getConnection() للتوافق مع أي كود قديم.
     */
    public function getConnection(): \PDO {
        return $this->conn;
    }

    // -------------------------------------------------------
    // Helper: تحويل type-string من MySQLi إلى PDO params
    // ('iss', $a, $b, $c) → [PDO::PARAM_INT, PDO::PARAM_STR, PDO::PARAM_STR]
    // يُبقي backward-compat مع جميع الـ callers الحاليين.
    // -------------------------------------------------------
    private function bindParams(
        \PDOStatement $stmt,
        string $types,
        array $params
    ): void {
        foreach ($params as $i => $val) {
            $typeChar = $types[$i] ?? 's';
            // Preserve SQL NULL even when the caller's declared type is int/bool.
            $pdoType = $val === null ? \PDO::PARAM_NULL : match($typeChar) {
                'i'     => \PDO::PARAM_INT,
                'b'     => \PDO::PARAM_BOOL,
                default => \PDO::PARAM_STR,   // 's', 'd' → STR (PDO converts floats fine)
            };
            // PDO positional params are 1-indexed
            $stmt->bindValue($i + 1, $val, $pdoType);
        }
    }

    /**
     * Apply transaction-local tenant identity to the exact connection that
     * executes the statement (primary or read replica). Standalone statements
     * use a short transaction; an active transaction cannot switch context.
     */
    private function withTenantContext(\PDO $pdo, callable $operation): mixed
    {
        $tenantId = '';
        $bypass = 'off';
        try {
            $resolvedTenant = \Ruya\Tenant\TenantContext::id();
            if ($resolvedTenant === null) {
                $bypass = 'on';
            } else {
                $tenantId = (string)$resolvedTenant;
            }
        } catch (\RuntimeException) {
            // Anonymous or unestablished contexts receive no tenant visibility.
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }

        try {
            if (!$ownsTransaction) {
                $state = $pdo->query(
                    "SELECT current_setting('ruya.context_set', true) AS context_set,
                            current_setting('ruya.tenant_id', true) AS tenant_id,
                            current_setting('ruya.tenant_bypass', true) AS tenant_bypass,
                            current_setting('ruya.user_id', true) AS user_id"
                )->fetch(\PDO::FETCH_ASSOC) ?: [];

                if (($state['context_set'] ?? '') === '1'
                    && (($state['tenant_id'] ?? '') !== $tenantId
                        || ($state['tenant_bypass'] ?? 'off') !== $bypass
                        || (int)($state['user_id'] ?? 0) !== $userId)) {
                    throw new \LogicException('A database transaction cannot change tenant or user context');
                }
            }

            $context = $pdo->prepare(
                "SELECT set_config('ruya.tenant_id', ?, true),
                        set_config('ruya.tenant_bypass', ?, true),
                        set_config('ruya.user_id', ?, true),
                        set_config('ruya.context_set', '1', true)"
            );
            $context->execute([$tenantId, $bypass, (string)$userId]);

            $result = $operation();
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * تنفيذ استعلام مع تسجيل الاستعلامات البطيئة.
     * API متوافق مع النسخة القديمة: query(sql, types, ...$params)
     *
     * يتحقق تلقائياً من تطابق عدد الـ params مع عدد الـ ? و types string
     */
    public function query(string $sql, string $types = '', mixed ...$params): \PDOStatement|bool {
        $this->queryCount++;
        $start = microtime(true);

        // ── Param count validation — يكتشف أخطاء التطوير مبكراً ──
        if ($params) {
            $placeholderCount = substr_count($sql, '?');
            $paramCount       = count($params);
            $typeLen          = strlen($types);

            if ($placeholderCount !== $paramCount) {
                Logger::error('DB param count mismatch', [
                    'expected' => $placeholderCount,
                    'got'      => $paramCount,
                    'sql'      => substr($sql, 0, 200),
                ]);
                if (defined('APP_ENV') && APP_ENV !== 'production') {
                    throw new \LogicException(
                        "DB param mismatch: {$placeholderCount} placeholders, {$paramCount} params. SQL: " . substr($sql, 0, 100)
                    );
                }
                return false;
            }

            if ($typeLen > 0 && $typeLen !== $paramCount) {
                Logger::error('DB types string length mismatch', [
                    'types_len'   => $typeLen,
                    'param_count' => $paramCount,
                    'sql'         => substr($sql, 0, 200),
                ]);
                if (defined('APP_ENV') && APP_ENV !== 'production') {
                    throw new \LogicException(
                        "DB types mismatch: types='{$types}' ({$typeLen} chars), params={$paramCount}"
                    );
                }
                // Auto-pad types string to avoid crash
                $types = str_pad($types, $paramCount, 's');
            }
        }

        try {
            $pdo = $this->selectConnection($sql);
            $stmt = $this->withTenantContext($pdo, function () use ($pdo, $sql, $types, $params) {
                if (empty($params)) {
                    return $pdo->query($sql);
                }
                $statement = $pdo->prepare($sql);
                $this->bindParams($statement, $types, $params);
                $statement->execute();
                return $statement;
            });
        } catch (\PDOException $e) {
            if (APP_ENV !== 'production') {
                Logger::error('Query failed', [
                    'sql'   => substr($sql, 0, 200),
                    'error' => $e->getMessage(),
                ]);
            } else {
                Logger::error('DB query error', ['code' => $e->getCode()]);
            }
            return false;
        }

        $elapsed = microtime(true) - $start;
        if ($elapsed > self::SLOW_QUERY_THRESHOLD) {
            Logger::warning(sprintf('[SLOW QUERY %.3fs] %s', $elapsed, substr($sql, 0, 300)), [
                'elapsed_ms' => (int)($elapsed * 1000),
                'params_count' => count($params),
            ]);
        }

        return $stmt;
    }

    /**
     * جلب صف واحد.
     */
    public function fetchOne(string $sql, string $types = '', mixed ...$params): ?array {
        $stmt = $this->query($sql, $types, ...$params);
        if ($stmt instanceof \PDOStatement) {
            return $stmt->fetch() ?: null;
        }
        return null;
    }

    /**
     * Cache identity must include the effective tenant and user. RLS results
     * can differ even when SQL and bound parameters are identical.
     */
    private function cacheScopeKey(): string
    {
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $roleId = (int)($_SESSION['role_id'] ?? 0);

        try {
            $tenantId = \Ruya\Tenant\TenantContext::id();
            $scope = $tenantId === null ? 'global' : 'tenant:' . $tenantId;
        } catch (\RuntimeException) {
            // Anonymous/pre-tenant operations may only see explicitly public
            // rows and the current user's own pre-auth membership records.
            $scope = 'unscoped';
        }

        return hash('sha256', json_encode(
            [$scope, $userId, $roleId],
            JSON_THROW_ON_ERROR
        ));
    }

    /**
     * جلب جميع الصفوف مع كاش داخل الـ request.
     */
    public function fetchAll(string $sql, string $types = '', mixed ...$params): array {
        $cacheKey = hash(
            'sha256',
            $this->cacheScopeKey() . "\0" . $sql . "\0" . $types . "\0"
                . json_encode($params, JSON_THROW_ON_ERROR)
        );
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $stmt = $this->query($sql, $types, ...$params);
        $rows = ($stmt instanceof \PDOStatement) ? $stmt->fetchAll() : [];

        if (preg_match('/^\\s*SELECT\\b/i', $sql) === 1 && count($rows) > 5) {
            $this->cache[$cacheKey] = $rows;
        }

        return $rows;
    }

    /**
     * مسح الكاش عند الكتابة.
     */
    public function clearCache(): void {
        $this->cache = [];
    }

    /**
     * fetchAll مع Redis/CacheManager cache عابر للـ requests.
     * للـ queries الثقيلة التي يُقرأ فيها نفس البيانات من users متعددين.
     *
     * @param int $ttl ثوانٍ (0 = بدون cache)
     */
    public function cachedFetchAll(int $ttl, string $sql, string $types = '', mixed ...$params): array {
        if ($ttl <= 0) return $this->fetchAll($sql, $types, ...$params);

        $key = 'db:' . hash(
            'sha256',
            $this->cacheScopeKey() . "\0" . $sql . "\0" . $types . "\0"
                . json_encode($params, JSON_THROW_ON_ERROR)
        );

        if (class_exists('Ruya\\Cache\\CacheManager')) {
            $cache = \Ruya\Cache\CacheManager::getInstance();
            $cached = $cache->get($key);
            if ($cached !== null) return (array)$cached;

            $rows = $this->fetchAll($sql, $types, ...$params);
            if (!empty($rows)) $cache->set($key, $rows, $ttl);
            return $rows;
        }

        return $this->fetchAll($sql, $types, ...$params);
    }

    /**
     * fetchOne مع cache.
     */
    public function cachedFetchOne(int $ttl, string $sql, string $types = '', mixed ...$params): ?array {
        if ($ttl <= 0) return $this->fetchOne($sql, $types, ...$params);

        $key = 'db1:' . hash(
            'sha256',
            $this->cacheScopeKey() . "\0" . $sql . "\0" . $types . "\0"
                . json_encode($params, JSON_THROW_ON_ERROR)
        );

        if (class_exists('Ruya\\Cache\\CacheManager')) {
            $cache = \Ruya\Cache\CacheManager::getInstance();
            $cached = $cache->get($key);
            if ($cached !== null) return (array)$cached;

            $row = $this->fetchOne($sql, $types, ...$params);
            if ($row !== null) $cache->set($key, $row, $ttl);
            return $row;
        }

        return $this->fetchOne($sql, $types, ...$params);
    }

    /**
     * Paginated fetchAll — keyset pagination (no OFFSET).
     * أسرع بكثير من LIMIT/OFFSET للصفحات البعيدة.
     *
     * @param string $sql    SQL مع :limit placeholder
     * @param int    $limit  عدد الصفوف
     * @param string $types  type string للـ params
     * @param mixed  ...$params params بدون limit
     */
    public function paginate(string $sql, int $limit = 20, string $types = '', mixed ...$params): array {
        $limit = min(max(1, $limit), 100); // حد أقصى 100
        $types .= 'i';
        $params[] = $limit;
        return $this->fetchAll($sql, $types, ...$params);
    }



    /**
     * إدراج وإرجاع الـ ID الجديد.
     * في PostgreSQL يجب تمرير اسم الـ sequence صراحةً إذا لزم،
     * لكن PDO::lastInsertId() تعمل تلقائياً مع SERIAL/IDENTITY.
     */
    /**
     * INSERT مع RETURNING تلقائي.
     *
     * إذا لم يحتوِ الـ SQL على RETURNING، يُضيفها تلقائياً بالاستدلال على
     * اسم الـ primary key من اسم الجدول (جدول_id convention).
     * إذا احتوى SQL على RETURNING بالفعل، يستخرج الـ id من النتيجة مباشرة.
     *
     * PostgreSQL لا يضمن lastInsertId() بدون RETURNING في multi-table transactions.
     */
    public function insert(string $sql, string $types = '', mixed ...$params): int|false {
        $sqlUpper = strtoupper(ltrim($sql));

        // إذا لم يوجد RETURNING — أضفه تلقائياً بالاستدلال على اسم الجدول
        if (!str_contains($sqlUpper, 'RETURNING')) {
            // استخرج اسم الجدول من: INSERT INTO table_name (
            if (preg_match('/INSERT\s+INTO\s+(\w+)/i', $sql, $m)) {
                $table  = $m[1];
                // convention: جدول اسمه courses → pk هو course_id
                // إذا كان الجدول users → user_id، quizzes → quiz_id، إلخ
                $pk = rtrim($table, 's') . '_id';  // courses→course_id، users→user_id
                // استثناءات شائعة
                $pkMap = [
                    'login_attempts'   => 'attempt_id',
                    'lesson_progress'  => 'progress_id',
                    'quiz_attempts'    => 'attempt_id',
                    'quiz_questions'   => 'question_id',
                    'quiz_answer_details' => 'detail_id',
                    'activity_log'     => 'log_id',
                    'security_events'  => 'event_id',
                    'failed_logins'    => 'id',
                    'suspicious_activity' => 'id',
                    'institution_users'   => 'id',
                    'payment_receipts'    => 'receipt_id',
                    'student_requests'    => 'request_id',
                    'teacher_notes'       => 'note_id',
                    'api_tokens'          => 'token_id',
                    'announcements'       => 'announcement_id',
                    'quiz_reports'        => 'report_id',
                    'invoices'            => 'invoice_id',
                    'subscription_plans'  => 'plan_id',
                ];
                $pk  = $pkMap[$table] ?? $pk;
                $sql = rtrim($sql) . " RETURNING {$pk}";
            }
        }

        $stmt = $this->query($sql, $types, ...$params);
        if ($stmt === false) return false;

        $this->clearCache();

        // استخراج الـ id من RETURNING مباشرة
        if ($stmt instanceof \PDOStatement) {
            $row = $stmt->fetch();
            if ($row) {
                $id = (int) reset($row);  // أول عمود في RETURNING
                return $id > 0 ? $id : false;
            }
        }

        return false;
    }

    /**
     * جلب عدد الصفوف — API لم يتغير.
     */
    public function count(string $sql, string $types = '', mixed ...$params): int {
        $result = $this->fetchOne($sql, $types, ...$params);
        return (int)($result[array_key_first($result ?? [])] ?? 0);
    }

    /**
     * @deprecated لا تستخدم escape() — استخدم prepared statements دائماً.
     * أُبقيت للتوافق فقط. ترمي exception إذا استُدعيت.
     */
    public function escape(string $value): string {
        throw new \LogicException(
            'Database::escape() غير مدعومة في PostgreSQL. استخدم prepared statements.'
        );
    }

    /**
     * آخر ID مُدرج في هذا الـ session.
     */
    public function lastInsertId(): int {
        return (int) $this->conn->lastInsertId();
    }

    // ---- Transactions ----

    public function beginTransaction(): void {
        $this->conn->beginTransaction();
        $this->withTenantContext($this->conn, static fn() => true);
    }

    public function commit(): void {
        $this->conn->commit();
    }

    public function rollback(): void {
        $this->conn->rollBack();
    }

    /**
     * تنفيذ callback داخل transaction — يُعيد نتيجة الـ callback.
     */
    public function transaction(callable $callback): mixed {
        $this->beginTransaction();
        try {
            $result = $callback();
            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->rollback();
            Logger::error('Transaction rolled back: ' . $e->getMessage());
            throw $e;
        }
    }

    /** عدد الاستعلامات في هذا الـ request */
    public function getQueryCount(): int {
        return $this->queryCount;
    }
}
