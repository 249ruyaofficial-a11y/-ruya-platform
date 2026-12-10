<?php
// =====================================================
// app/Services/NotificationService.php
// النظام الموحد للإشعارات — يحل محل Notify.php
// لكن Notify.php يبقى كـ facade للكود القديم
// =====================================================
namespace Ruya\App\Services;

use Ruya\App\Repositories\NotificationRepository;
use Ruya\App\Contracts\NotificationRepositoryInterface;
use Ruya\Core\Logger;

class NotificationService
{
    private NotificationRepositoryInterface $repo;

    public function __construct(NotificationRepositoryInterface $repo)
    {
        $this->repo = $repo;
    }

    // ── Send ─────────────────────────────────────────

    public function send(
        int    $userId,
        string $title,
        string $body        = '',
        string $type        = 'info',
        string $link        = '',
        int    $priority    = 0,
        ?array $meta        = null,
        ?string $actionLabel = null,
        ?string $actionUrl   = null,
        ?string $expiresAt   = null
    ): int|false {
        return $this->repo->insert(compact(
            'userId', 'title', 'body', 'type', 'link',
            'priority', 'meta', 'actionLabel', 'actionUrl', 'expiresAt'
        ) + ['user_id' => $userId,
             'action_label' => $actionLabel,
             'action_url'   => $actionUrl,
             'expires_at'   => $expiresAt]);
    }

    public function broadcast(
        string $title,
        string $body          = '',
        string $type          = 'info',
        ?int   $institutionId = null,
        ?int   $roleId        = null,
        int    $priority      = 0
    ): int {
        $users = $this->repo->getUsersForBroadcast($institutionId, $roleId);
        $rows  = array_map(fn($u) => [
            'user_id'  => $u['user_id'],
            'title'    => $title,
            'body'     => $body,
            'type'     => $type,
            'priority' => $priority,
        ], $users);
        return $this->repo->bulkInsert($rows);
    }

    // ── Read / Archive ────────────────────────────────

    public function getForUser(int $userId, array $options = []): array
    {
        $page    = (int)($options['page']    ?? 1);
        $perPage = (int)($options['perPage'] ?? 20);
        $offset  = ($page - 1) * $perPage;

        $rows  = $this->repo->findForUser(
            $userId,
            (bool)($options['unread_only']       ?? false),
            (bool)($options['include_archived']  ?? false),
            $perPage, $offset
        );
        $total = $this->repo->countForUser($userId, (bool)($options['unread_only'] ?? false));
        $unread= $this->repo->countForUser($userId, true);

        return ['rows' => $rows, 'total' => $total, 'unread' => $unread];
    }

    public function markRead(int $notifId, int $userId): bool
    {
        return $this->repo->markRead($notifId, $userId);
    }

    public function markAllRead(int $userId): int
    {
        return $this->repo->markAllRead($userId);
    }

    public function archive(int $notifId, int $userId): bool
    {
        return $this->repo->archive($notifId, $userId);
    }

    public function archiveAllRead(int $userId): int
    {
        return $this->repo->archiveAllRead($userId);
    }

    public function delete(int $notifId, int $userId): bool
    {
        return $this->repo->delete($notifId, $userId);
    }

    public function unreadCount(int $userId): int
    {
        return $this->repo->countForUser($userId, true);
    }

    // ── Typed Shortcuts ───────────────────────────────

    public function gradePosted(int $studentId, string $subject, string $score): void
    {
        $this->send($studentId,
            "📊 نتيجة جديدة: {$subject}",
            "حصلت على {$score} في {$subject}",
            'grade', '', 1
        );
    }

    public function newAssignment(int $studentId, string $course, string $title, string $link = ''): void
    {
        $this->send($studentId,
            "📝 واجب جديد: {$title}",
            "كورس: {$course}",
            'assignment', $link, 1
        );
    }

    public function absenceRecorded(int $studentId, string $course, string $date): void
    {
        $this->send($studentId,
            "⚠️ غياب مُسجَّل",
            "تم تسجيل غيابك في {$course} بتاريخ {$date}",
            'absence', '', 2,  // priority 2 = urgent
            ['course' => $course, 'date' => $date]
        );
    }

    public function examScheduled(int $userId, string $examTitle, string $date, string $link = ''): void
    {
        $this->send($userId,
            "📅 امتحان قادم: {$examTitle}",
            "موعد الامتحان: {$date}",
            'exam', $link, 1,
            null, 'عرض الامتحان', $link
        );
    }

    public function paymentStatus(int $userId, string $status, string $amount = ''): void
    {
        $labels = ['approved' => '✅ تمت الموافقة', 'rejected' => '❌ تم الرفض', 'pending' => '⏳ قيد المراجعة'];
        $this->send($userId,
            $labels[$status] ?? "💳 تحديث الدفع",
            $amount ? "المبلغ: {$amount}" : '',
            'payment', '', 1
        );
    }

    public function systemAnnouncement(string $title, string $body, ?int $institutionId = null): int
    {
        return $this->broadcast($title, $body, 'announcement', $institutionId, null, 0);
    }

    public function welcomeUser(int $userId, string $name): void
    {
        $this->send($userId,
            "🎉 مرحباً {$name}!",
            "يسعدنا انضمامك لمنصة رؤية.",
            'success', '/', 0
        );
    }
}
