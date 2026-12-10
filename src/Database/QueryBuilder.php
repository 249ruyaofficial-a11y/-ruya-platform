<?php
namespace Ruya\Database;

/**
 * QueryBuilder — keyset + offset + cursor pagination
 */
class QueryBuilder
{
    // PHASE 3: Whitelist شاملة للأعمدة المسموح باستخدامها

    /** Cursor/Keyset pagination columns */
    private const ALLOWED_CURSOR_COLUMNS = [
        'created_at', 'updated_at', 'graded_at', 'submitted_at',
        'course_id', 'user_id', 'grade_id', 'notification_id',
        'announcement_id', 'receipt_id', 'enrollment_id', 'exam_id',
        'lesson_id', 'section_id', 'attendance_id', 'assignment_id',
        'audit_id', 'job_id', 'id',
    ];

    /** ORDER BY columns whitelist */
    private const ALLOWED_ORDER_COLUMNS = [
        'id', 'created_at', 'updated_at', 'deleted_at', 'graded_at', 'submitted_at',
        'title', 'name', 'username', 'email', 'score', 'percentage',
        'is_published', 'is_active', 'status', 'priority', 'order_num',
        'course_id', 'user_id', 'grade_id', 'enrollment_id', 'institution_id',
        'exam_id', 'lesson_id', 'notification_id', 'announcement_id',
        'start_date', 'end_date', 'due_date', 'completed_at',
    ];

    /** GROUP BY columns whitelist */
    private const ALLOWED_GROUP_COLUMNS = [
        'institution_id', 'user_id', 'course_id', 'grade_id', 'role_id',
        'status', 'is_published', 'is_active', 'type', 'category',
        'created_at', 'updated_at', 'month', 'year', 'week',
    ];

    /** SELECT columns whitelist (للـ dynamic selects) */
    private const ALLOWED_SELECT_COLUMNS = [
        '*', 'COUNT(*)', 'COUNT(DISTINCT',
        'id', 'title', 'name', 'username', 'email', 'status',
        'institution_id', 'user_id', 'course_id', 'created_at', 'updated_at',
        'is_published', 'is_active', 'score', 'percentage', 'type',
    ];

    /** Aggregate functions whitelist */
    private const ALLOWED_AGGREGATES = [
        'COUNT', 'SUM', 'AVG', 'MAX', 'MIN',
        'COUNT DISTINCT', 'COALESCE', 'NULLIF',
    ];

    /** ORDER directions */
    private const ALLOWED_DIRECTIONS = ['ASC', 'DESC'];

    public function __construct(private \Database $db) {}

    /**
     * التحقق من أن اسم العمود ضمن الـ whitelist — منع SQL injection
     */
    private function validateColumn(string $col): void
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/', $col)) {
            \Logger::security('QUERY_BUILDER_INVALID_COLUMN', [
                'column' => $col, 'user_id' => $_SESSION['user_id'] ?? null,
            ]);
            throw new \InvalidArgumentException("اسم عمود غير صالح: {$col}");
        }
        $colName = strpos($col, '.') !== false ? explode('.', $col)[1] : $col;
        if (!in_array($colName, self::ALLOWED_CURSOR_COLUMNS, true)) {
            \Logger::security('QUERY_BUILDER_COLUMN_NOT_WHITELISTED', [
                'column' => $col, 'user_id' => $_SESSION['user_id'] ?? null,
            ]);
            throw new \InvalidArgumentException("العمود '{$col}' غير مسموح باستخدامه في pagination");
        }
    }

    /**
     * PHASE 3: ORDER BY column validation مع whitelist شاملة
     */
    public function validateOrderColumn(string $col): void
    {
        $colName = strpos($col, '.') !== false ? explode('.', $col)[1] : $col;
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/', $colName)) {
            \Logger::security('QUERY_BUILDER_ORDER_INJECTION', [
                'column' => $col, 'user_id' => $_SESSION['user_id'] ?? null,
            ]);
            throw new \InvalidArgumentException("عمود ORDER BY غير صالح: {$col}");
        }
        if (!in_array($colName, self::ALLOWED_ORDER_COLUMNS, true)) {
            throw new \InvalidArgumentException("عمود ORDER BY غير مسموح: {$col}");
        }
    }

    /**
     * PHASE 3: GROUP BY column validation
     */
    public function validateGroupColumn(string $col): void
    {
        $colName = strpos($col, '.') !== false ? explode('.', $col)[1] : $col;
        if (!in_array($colName, self::ALLOWED_GROUP_COLUMNS, true)) {
            throw new \InvalidArgumentException("عمود GROUP BY غير مسموح: {$col}");
        }
    }

    /**
     * PHASE 3: Aggregate function validation
     */
    public function validateAggregate(string $fn): void
    {
        $fnUpper = strtoupper($fn);
        foreach (self::ALLOWED_AGGREGATES as $allowed) {
            if (str_starts_with($fnUpper, $allowed)) return;
        }
        throw new \InvalidArgumentException("Aggregate function غير مسموح: {$fn}");
    }

    /**
     * PHASE 3: ORDER BY builder آمن
     * بدلاً من تمرير ORDER BY كـ string حر في SQL
     */
    public function buildOrderBy(array $orderSpec): string
    {
        if (empty($orderSpec)) return '';

        $parts = [];
        foreach ($orderSpec as $col => $dir) {
            $dir = strtoupper($dir);
            if (!in_array($dir, self::ALLOWED_DIRECTIONS, true)) {
                $dir = 'ASC';
            }
            $this->validateOrderColumn($col);
            $colName = strpos($col, '.') !== false ? $col : $col;
            $parts[] = "{$colName} {$dir}";
        }

        return $parts ? 'ORDER BY ' . implode(', ', $parts) : '';
    }

    /**
     * PHASE 3: Paginated query builder آمن مع ORDER BY و GROUP BY
     */
    public function safeQuery(
        string $baseSQL,
        array  $orderSpec  = ['created_at' => 'DESC'],
        array  $groupCols  = [],
        int    $limit      = 20,
        int    $offset     = 0,
        string $types      = '',
        mixed  ...$params
    ): array {
        $limit  = min(max(1, $limit), 100);
        $offset = max(0, $offset);

        $orderSQL = $this->buildOrderBy($orderSpec);

        $groupSQL = '';
        if ($groupCols) {
            foreach ($groupCols as $g) $this->validateGroupColumn($g);
            $groupSQL = 'GROUP BY ' . implode(', ', $groupCols);
        }

        $types  .= 'ii';
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->fetchAll(
            "{$baseSQL} {$groupSQL} {$orderSQL} LIMIT ? OFFSET ?",
            $types, ...$params
        );
    }

    /**
     * Keyset Pagination — أسرع من OFFSET للصفحات البعيدة (page 10+)
     * يُستخدم للـ feeds والقوائم الطويلة
     *
     * مثال SQL:
     *   "SELECT * FROM courses WHERE is_published=TRUE %KEYSET%
     *    ORDER BY created_at DESC, course_id DESC"
     */
    public function keyset(
        string $sql,
        string $cursorCol,
        string $cursorId,
        mixed  $cursorVal,
        mixed  $cursorIdVal,
        int    $limit = 20,
        string $types = '',
        mixed  ...$baseParams
    ): array {
        // ── Whitelist validation ──
        $this->validateColumn($cursorCol);
        $this->validateColumn($cursorId);

        $limit = min(max(1, $limit), 100);

        if ($cursorVal !== null && $cursorIdVal !== null) {
            $sql   = str_replace('%KEYSET%', "AND ({$cursorCol}, {$cursorId}) < (?, ?)", $sql);
            $types .= 'si';
            $baseParams[] = $cursorVal;
            $baseParams[] = (int)$cursorIdVal;
        } else {
            $sql = str_replace('%KEYSET%', '', $sql);
        }

        return $this->db->fetchAll($sql . " LIMIT {$limit}", $types, ...$baseParams);
    }

    /**
     * OFFSET Pagination — للـ admin tables الصغيرة مع total count
     */
    public function offset(
        string $sql,
        int    $page     = 1,
        int    $limit    = 20,
        string $countSql = '',
        string $types    = '',
        mixed  ...$params
    ): array {
        $limit  = min(max(1, $limit), 100);
        $offset = (max(1, $page) - 1) * $limit;

        $rows  = $this->db->fetchAll($sql . " LIMIT {$limit} OFFSET {$offset}", $types, ...$params);
        $total = $countSql ? (int)($this->db->fetchOne($countSql, $types, ...$params)['count'] ?? 0) : 0;

        return [
            'data'        => $rows,
            'page'        => $page,
            'limit'       => $limit,
            'total'       => $total,
            'total_pages' => $total > 0 ? (int)ceil($total / $limit) : null,
            'has_next'    => count($rows) === $limit,
        ];
    }

    /**
     * Cursor Pagination — للـ API mobile/infinite scroll
     */
    public function cursor(
        string $sql,
        string $cursorField,
        mixed  $afterCursor,
        int    $limit  = 20,
        string $types  = '',
        mixed  ...$params
    ): array {
        // ── Whitelist validation ──
        $this->validateColumn($cursorField);

        $limit = min(max(1, $limit), 100);

        if ($afterCursor !== null) {
            $sql   .= " AND {$cursorField} > ?";
            $types .= 's';
            $params[] = $afterCursor;
        }

        $rows    = $this->db->fetchAll($sql . " ORDER BY {$cursorField} ASC LIMIT " . ($limit + 1), $types, ...$params);
        $hasNext = count($rows) > $limit;
        if ($hasNext) array_pop($rows);

        return [
            'data'        => $rows,
            'next_cursor' => ($hasNext && !empty($rows)) ? (string)end($rows)[$cursorField] : null,
            'has_next'    => $hasNext,
            'limit'       => $limit,
        ];
    }
}
