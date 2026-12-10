<?php
namespace Ruya\Core;

// =====================================================
// core/Notify.php — Async Notification System
// DB writes → JobQueue (Redis → DB fallback)
// Real-time → SSE endpoint (api/v1/notifications/stream.php)
// =====================================================

class Notify
{
    // Threshold: broadcast > this count → always async
    private const ASYNC_THRESHOLD = 1;

    // ════════════════════════════════════════════
    // Core send — always async via queue
    // ════════════════════════════════════════════

    /**
     * إرسال إشعار لمستخدم واحد — Async عبر Queue
     * (لا يحجب الـ request)
     */
    public static function send(
        int    $userId,
        string $title,
        string $body  = '',
        string $type  = 'info',
        string $link  = ''
    ): bool {
        // For critical/immediate: write direct then queue SSE push
        if (in_array($type, ['error', 'security', 'payment'])) {
            return self::sendSync($userId, $title, $body, $type, $link);
        }

        return \Ruya\Queue\JobQueue::dispatch(
            \Ruya\Mail\Jobs\SendNotificationJob::class,
            compact('userId', 'title', 'body', 'type', 'link'),
            'high'
        );
    }

    /**
     * إرسال فوري (synchronous) — للإشعارات الحرجة فقط
     */
    public static function sendSync(
        int    $userId,
        string $title,
        string $body  = '',
        string $type  = 'info',
        string $link  = ''
    ): bool {
        $tenantId = \Ruya\Tenant\TenantContext::id();
        if ($tenantId !== null) {
            $belongsToTenant = Database::getInstance()->fetchOne(
                'SELECT 1 FROM institution_users WHERE user_id=? AND institution_id=? LIMIT 1',
                'ii', $userId, $tenantId
            );
            if (!$belongsToTenant) {
                Logger::security('CROSS_TENANT_SYNC_NOTIFICATION_BLOCKED', [
                    'target_user_id' => $userId,
                    'tenant_id' => $tenantId,
                ]);
                return false;
            }
        }
        $db = Database::getInstance();
        $ok = (bool)$db->query(
            "INSERT INTO notifications (user_id, title, body, type, link, created_at)
             VALUES (?,?,?,?,?,NOW())",
            'issss', $userId, $title, $body, $type, $link
        );

        // Invalidate unread-count cache
        if (class_exists('Ruya\\Cache\\CacheManager')) {
            \Ruya\Cache\CacheManager::getInstance()->forget("notif_count:{$userId}");
        }

        return $ok;
    }

    /**
     * Broadcast — إرسال جماعي دائماً Async
     * يُجمّع في job واحد بدلاً من N jobs
     */
    public static function broadcast(
        string $title,
        string $body,
        string $type          = 'system',
        ?int   $institutionId = null,
        ?int   $roleId        = null
    ): void {
        \Ruya\Queue\JobQueue::dispatch(
            \Ruya\Mail\Jobs\BroadcastNotificationJob::class,
            compact('title', 'body', 'type', 'institutionId', 'roleId'),
            'low'  // low priority — non-urgent
        );
    }

    // ════════════════════════════════════════════
    // Read operations — cached
    // ════════════════════════════════════════════

    public static function unreadCount(int $userId): int
    {
        $key = "notif_count:{$userId}";

        if (class_exists('Ruya\\Cache\\CacheManager')) {
            $cache = \Ruya\Cache\CacheManager::getInstance();
            $cached = $cache->get($key);
            if ($cached !== null) return (int)$cached;
        }

        $db    = Database::getInstance();
        $count = $db->count(
            "SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=FALSE",
            'i', $userId
        );

        if (isset($cache)) $cache->set($key, $count, 30);
        return $count;
    }

    public static function getRecent(int $userId, int $limit = 10): array
    {
        return Database::getInstance()->fetchAll(
            "SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT ?",
            'ii', $userId, $limit
        );
    }

    // ════════════════════════════════════════════
    // Write operations
    // ════════════════════════════════════════════

    public static function markRead(int $notificationId, int $userId): bool
    {
        $ok = (bool)Database::getInstance()->query(
            "UPDATE notifications SET is_read=TRUE, read_at=NOW()
             WHERE notification_id=? AND user_id=?",
            'ii', $notificationId, $userId
        );
        if ($ok && class_exists('Ruya\\Cache\\CacheManager')) {
            \Ruya\Cache\CacheManager::getInstance()->forget("notif_count:{$userId}");
        }
        return $ok;
    }

    public static function markAllRead(int $userId): bool
    {
        $ok = (bool)Database::getInstance()->query(
            "UPDATE notifications SET is_read=TRUE, read_at=NOW() WHERE user_id=? AND is_read=FALSE",
            'i', $userId
        );
        if ($ok && class_exists('Ruya\\Cache\\CacheManager')) {
            \Ruya\Cache\CacheManager::getInstance()->forget("notif_count:{$userId}");
        }
        return $ok;
    }

    // ════════════════════════════════════════════
    // Email shortcuts — all async via queue
    // ════════════════════════════════════════════

    public static function sendEmail(
        string $to,
        string $subject,
        string $template,
        array  $vars      = [],
        string $queue     = 'default'
    ): bool {
        return \Ruya\Queue\JobQueue::dispatch(
            \Ruya\Mail\Jobs\SendEmailJob::class,
            compact('to', 'subject', 'template', 'vars'),
            $queue
        );
    }

    // ════════════════════════════════════════════
    // Typed notification shortcuts
    // ════════════════════════════════════════════

    public static function newAssignment(int $studentId, string $courseTitle, string $assignTitle, string $link = ''): void {
        self::send($studentId, "📝 واجب جديد في {$courseTitle}", $assignTitle, 'assignment', $link);
    }

    public static function gradePosted(int $studentId, string $subject, $score, string $link = ''): void {
        self::send($studentId, "📊 نتيجة جديدة في {$subject}", "حصلت على {$score} درجة", 'grade', $link);
    }

    public static function paymentVerified(int $userId, string $status): void {
        $icon = $status === 'verified' ? '✅' : '❌';
        $msg  = $status === 'verified' ? 'تم قبول إيصال الدفع' : 'تم رفض إيصال الدفع';
        // Payment is critical → sync
        self::sendSync($userId, "{$icon} {$msg}", '', $status === 'verified' ? 'success' : 'warning');
        // Also email
        self::sendEmail('', "إشعار دفع - {$msg}", 'payment_status', ['status' => $status], 'high');
    }

    public static function requestStatusChanged(int $userId, string $requestTitle, string $status): void {
        $labels = ['approved' => '✅ تمت الموافقة', 'rejected' => '❌ تم الرفض', 'processing' => '⏳ قيد المعالجة'];
        $label  = $labels[$status] ?? 'تحديث الطلب';
        self::send($userId, "{$label}: {$requestTitle}", '', 'info');
    }

    public static function welcomeUser(int $userId, string $email, string $name): void {
        self::send($userId, "🎉 مرحباً {$name}!", 'تم إنشاء حسابك بنجاح', 'success');
        self::sendEmail($email, 'مرحباً بك في منصة رؤية', 'welcome', ['name' => $name], 'high');
    }

    public static function courseEnrolled(int $studentId, string $courseTitle, string $email): void {
        self::send($studentId, "📚 تم التسجيل في {$courseTitle}", '', 'success');
        self::sendEmail($email, "تأكيد التسجيل في {$courseTitle}", 'enrollment', ['course' => $courseTitle]);
    }

    /** الـ Service الحقيقي — يُستخدم داخلياً */
    private static function svc(): \Ruya\App\Services\NotificationService
    {
        static $s = null;
        return $s ??= new \Ruya\App\Services\NotificationService();
    }

    /** Absence notification — جديد */
    public static function absenceRecorded(int $studentId, string $course, string $date): void
    {
        self::svc()->absenceRecorded($studentId, $course, $date);
    }

    /** Exam notification — جديد */
    public static function examScheduled(int $userId, string $examTitle, string $date, string $link = ''): void
    {
        self::svc()->examScheduled($userId, $examTitle, $date, $link);
    }

    /** Archive all read — جديد */
    public static function archiveAllRead(int $userId): int
    {
        return self::svc()->archiveAllRead($userId);
    }

    /** System announcement broadcast — جديد */
    public static function systemAnnouncement(string $title, string $body, ?int $instId = null): int
    {
        return self::svc()->systemAnnouncement($title, $body, $instId);
    }

}