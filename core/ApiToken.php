<?php
namespace Ruya\Core;

// =====================================================
// core/ApiToken.php — إدارة API Tokens
// =====================================================

class ApiToken {

    /**
     * توليد token جديد للمستخدم
     */
    public static function generate(int $userId, string $name = 'default'): string {
        $db    = Database::getInstance();
        $token = bin2hex(random_bytes(32)); // 64-char hex
        $hash  = self::hashToken($token);
        // expires_at يُحسَّب في PostgreSQL مباشرة — أكثر دقة مع timezone
    // $exp محسوب في PostgreSQL مباشرة بـ NOW() + INTERVAL — السطر التالي غير مستخدم

        // احذف token قديم بنفس الاسم
        $db->query(
            "DELETE FROM api_tokens WHERE user_id=? AND name=?",
            'is', $userId, $name
        );

        // RETURNING token_id — يضمن عمل lastInsertId() في PostgreSQL حتى داخل multi-table transactions
        $stmt = $db->query(
            "INSERT INTO api_tokens (user_id, token_hash, name, expires_at)
             VALUES (?,?,?, NOW() + (? * INTERVAL '1 second'))
             RETURNING token_id",
            'issi', $userId, $hash, $name, API_TOKEN_LIFETIME
        );
        if (!$stmt || !$stmt->fetch()) {
            throw new \RuntimeException('فشل إنشاء API token');
        }

        return $token; // يُرسل مرة واحدة فقط للمستخدم
    }

    /**
     * التحقق من token في الـ request وإعادة بيانات المستخدم
     */
    public static function verify(string $rawToken): ?array {
        if (strlen($rawToken) !== 64) return null;

        $db   = Database::getInstance();
        $hash = self::hashToken($rawToken);

        // v18 CRITICAL FIX: كانت هذه الاستعلام لا تُعيد institution_id أو
        // u.deleted_at — كل طلب API عبر Bearer token كان
        // $_SESSION['institution_id'] يُضبَط null دائماً بغض النظر عن
        // المؤسسة الفعلية، مما يجعل TenantContext::id() يعامل الجميع
        // كـ Owner/Admin غير مقيّد. وu.deleted_at كان يُقرأ لاحقاً دون أن
        // يُختار في SELECT، فمستخدم محذوف حذفاً ناعماً كان يستمر بالمصادقة.
        $row = AuthDatabase::fetchOne(
            "SELECT t.*, u.user_id, u.username, u.email, u.role_id, u.is_active, u.deleted_at,
             r.role_name
             FROM api_tokens t
             JOIN users u ON t.user_id=u.user_id
             JOIN roles r ON u.role_id=r.role_id
             WHERE t.token_hash=?
               AND t.is_revoked=FALSE
               AND t.expires_at > NOW()
               AND u.is_active=TRUE
             LIMIT 1",
            's', $hash
        );

        if (!$row) return null;

        // The token hash and active account are verified before establishing
        // the user identity used to read that user's institution memberships.
        $_SESSION['user_id'] = (int)$row['user_id'];
        $row['institution_id'] = null;
        if (in_array((int)$row['role_id'], [ROLE_INSTITUTION, ROLE_TEACHER, ROLE_STUDENT, ROLE_PARENT], true)) {
            $membership = $db->fetchOne(
                "SELECT institution_id FROM institution_users
                 WHERE user_id=? ORDER BY joined_at ASC LIMIT 1",
                'i', (int)$row['user_id']
            );
            $row['institution_id'] = $membership['institution_id'] ?? null;
        }

        // تحديث last_used + last_used_ip + deleted_at check
        $ip = filter_var(
            $_SERVER['REMOTE_ADDR'] ?? '',
            FILTER_VALIDATE_IP
        ) ?: null;

        // Also verify user not soft-deleted
        if (!empty($row['deleted_at'])) return null;

        $db->query(
            "UPDATE api_tokens SET last_used_at=NOW(), last_used_ip=?::inet WHERE token_id=?",
            'si', $ip, $row['token_id']
        );

        return $row;
    }

    /**
     * استخراج token من Authorization header
     * صيغة: "Bearer <token>"
     */
    public static function fromRequest(): ?string {
        $header = $_SERVER['HTTP_AUTHORIZATION']
               ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
               ?? '';

        if (str_starts_with($header, 'Bearer ')) {
            $token = trim(substr($header, 7));
            return strlen($token) === 64 ? $token : null;
        }

        // query string token محذوف — يُسجَّل في server logs (خطر أمني)

        return null;
    }

    /**
     * إلغاء token
     */
    public static function revoke(int $userId, string $name = 'default'): void {
        $db = Database::getInstance();
        $db->query(
            "UPDATE api_tokens SET is_revoked=TRUE WHERE user_id=? AND name=?",
            'is', $userId, $name
        );
    }

    /**
     * إلغاء جميع tokens المستخدم
     */
    public static function revokeAll(int $userId): void {
        $db = Database::getInstance();
        $db->query("UPDATE api_tokens SET is_revoked=TRUE WHERE user_id=?", 'i', $userId);
    }

    private static function hashToken(string $token): string {
        return hash('sha256', $token . API_SECRET);
    }
}
