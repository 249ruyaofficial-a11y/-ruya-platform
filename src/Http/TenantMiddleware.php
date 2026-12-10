<?php
// =====================================================
// src/Http/TenantMiddleware.php
// Route-level Tenant Isolation
// يمنع مستخدمي مؤسسة من الوصول لبيانات مؤسسة أخرى
// =====================================================
namespace Ruya\Http;

use Ruya\Core\{Database, Auth, Gate, Logger};
use Ruya\Tenant\TenantContext;

class TenantMiddleware
{
    /**
     * Whitelist للجداول المسموح بها في enforceIsolation
     * كل جدول → أعمدة PK المقبولة
     */
    private const ALLOWED_TABLES = [
        'courses'      => ['course_id', 'id'],
        'users'        => ['user_id', 'id'],
        'quizzes'      => ['quiz_id', 'id'],
        'enrollments'  => ['enrollment_id', 'id'],
        'grades'       => ['grade_id', 'id'],
        'assignments'  => ['assignment_id', 'id'],
        'announcements'=> ['announcement_id', 'id'],
        'payment_receipts' => ['receipt_id', 'id'],
    ];

    /**
     * يُشغَّل في بداية كل API request يحتاج isolation
     * يتحقق أن resource_institution_id == session_institution_id
     */
    public static function enforceIsolation(
        string $table,
        int    $resourceId,
        string $pkColumn = 'id'
    ): void {
        // ── Whitelist validation — منع SQL Injection ──
        if (!array_key_exists($table, self::ALLOWED_TABLES)) {
            Logger::warning('TenantMiddleware: unknown table rejected', ['table' => $table]);
            \Ruya\Core\ApiResponse::error(400, 'جدول غير مدعوم');
        }

        if (!in_array($pkColumn, self::ALLOWED_TABLES[$table], true)) {
            Logger::warning('TenantMiddleware: unknown pk column rejected', [
                'table' => $table, 'pkColumn' => $pkColumn,
            ]);
            \Ruya\Core\ApiResponse::error(400, 'عمود غير مدعوم');
        }

        // Owner/Admin: يرون كل شيء
        if (Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) return;

        $sessionInstId = TenantContext::require();
        $db = Database::getInstance();

        if ($table === 'users') {
            $row = $db->fetchOne(
                'SELECT institution_id FROM institution_users WHERE user_id=? AND institution_id=? LIMIT 1',
                'ii', $resourceId, $sessionInstId
            );
        } elseif ($table === 'assignments') {
            $row = $db->fetchOne(
                'SELECT c.institution_id FROM assignments a JOIN courses c ON c.course_id=a.course_id WHERE a.assignment_id=? LIMIT 1',
                'i', $resourceId
            );
        } else {
            $row = $db->fetchOne(
                "SELECT institution_id FROM {$table} WHERE {$pkColumn} = ?",
                'i', $resourceId
            );
        }

        if (!$row) return; // لا يوجد أو لا توجد عضوية؛ ستُخفى النتيجة لاحقاً

        $resourceInstId = (int)($row['institution_id'] ?? 0);

        if ($resourceInstId <= 0 || $resourceInstId !== $sessionInstId) {
            Logger::warning('Tenant isolation violation', [
                'user_id'          => $_SESSION['user_id'] ?? null,
                'session_inst'     => $sessionInstId,
                'resource_inst'    => $resourceInstId,
                'table'            => $table,
                'resource_id'      => $resourceId,
            ]);
            \Ruya\Core\ApiResponse::forbidden('لا تملك صلاحية الوصول لهذا المورد');
        }
    }

    /**
     * يُضيف institution_id للـ query parameters تلقائياً
     * عند GET requests لـ resources متعددة
     */
    public static function scopeToCurrentTenant(array &$conditions, array &$params, string &$types): void
    {
        if (Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) return;

        $instId = TenantContext::require();

        $conditions[] = 'institution_id = ?';
        $params[]     = $instId;
        $types       .= 'i';
    }

    /**
     * تحقق أن الـ institution_id المُرسَل في الـ body
     * يطابق institution الـ session (لمنع IDOR)
     */
    public static function validateInstitutionId(int $submittedInstId): void
    {
        if (Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) return;

        $sessionInstId = TenantContext::require();

        if ($submittedInstId <= 0 || $submittedInstId !== $sessionInstId) {
            \Ruya\Core\ApiResponse::forbidden('institution_id لا يطابق مؤسستك');
        }
    }

    /**
     * Middleware جاهز للـ Router:
     * يمنع الوصول إذا لم يكن المستخدم منتمياً لأي مؤسسة
     */
    public static function requireInstitution(): void
    {
        Auth::requireLogin();

        $roleId = (int)($_SESSION['role_id'] ?? 0);
        if (in_array($roleId, [ROLE_OWNER, ROLE_ADMIN], true)) return;

        try {
            TenantContext::require();
        } catch (\RuntimeException) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'يجب الانتماء لمؤسسة']);
            exit;
        }
    }
}
