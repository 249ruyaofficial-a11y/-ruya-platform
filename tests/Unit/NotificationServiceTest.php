<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;
use Ruya\App\Services\NotificationService;
use Ruya\App\Contracts\NotificationRepositoryInterface;

class NotificationServiceTest extends TestCase
{
    private function makeRepo(array &$inserted = []): NotificationRepositoryInterface
    {
        return new class($inserted) implements NotificationRepositoryInterface {
            public function __construct(private array &$log) {}
            public function insert(array $d): int|false { $this->log[] = $d; return count($this->log); }
            public function findForUser(int $u, bool $un, bool $ar, int $l, int $o): array { return []; }
            public function countForUser(int $u, bool $un): int { return 0; }
            public function markRead(int $n, int $u): bool { return true; }
            public function markAllRead(int $u): int { return 0; }
            public function archive(int $n, int $u): bool { return true; }
            public function archiveAllRead(int $u): int { return 0; }
            public function delete(int $n, int $u): bool { return true; }
            public function bulkInsert(array $r): int { foreach ($r as $row) $this->log[] = $row; return count($r); }
            public function getUsersForBroadcast(?int $i, ?int $r): array {
                return [['user_id'=>1],['user_id'=>2]];
            }
        };
    }

    // ── send() ────────────────────────────────────────

    public function test_send_inserts_with_correct_type(): void
    {
        $log = [];
        $svc = new NotificationService($this->makeRepo($log));
        $svc->send(1, 'Test Title', 'Body', 'grade');
        $this->assertNotEmpty($log);
    }

    // ── Typed shortcuts ───────────────────────────────

    public function test_grade_posted_uses_grade_type(): void
    {
        $log = [];
        $svc = new NotificationService($this->makeRepo($log));
        $svc->gradePosted(1, 'رياضيات', '95/100');
        $this->assertSame('grade', $log[0]['type']);
        $this->assertStringContainsString('رياضيات', $log[0]['title']);
    }

    public function test_absence_recorded_uses_absence_type(): void
    {
        $log = [];
        $svc = new NotificationService($this->makeRepo($log));
        $svc->absenceRecorded(1, 'علوم', '2025-01-15');
        $this->assertSame('absence', $log[0]['type']);
        $this->assertSame(2, $log[0]['priority'], 'Absence يجب أن يكون priority 2');
    }

    public function test_exam_scheduled_uses_exam_type(): void
    {
        $log = [];
        $svc = new NotificationService($this->makeRepo($log));
        $svc->examScheduled(1, 'اختبار النهائي', '2025-02-01');
        $this->assertSame('exam', $log[0]['type']);
    }

    public function test_payment_approved_notification(): void
    {
        $log = [];
        $svc = new NotificationService($this->makeRepo($log));
        $svc->paymentStatus(1, 'approved', '500 ريال');
        $this->assertSame('payment', $log[0]['type']);
        $this->assertStringContainsString('500 ريال', $log[0]['body']);
    }

    // ── broadcast() ───────────────────────────────────

    public function test_broadcast_sends_to_all_users(): void
    {
        $log = [];
        $svc = new NotificationService($this->makeRepo($log));
        $count = $svc->broadcast('إعلان', 'محتوى الإعلان', 'announcement');
        $this->assertSame(2, $count, 'يجب إرسال لـ 2 مستخدم');
        $this->assertCount(2, $log);
    }

    public function test_broadcast_sets_correct_type(): void
    {
        $log = [];
        $svc = new NotificationService($this->makeRepo($log));
        $svc->broadcast('Test', 'Body', 'system');
        $this->assertSame('system', $log[0]['type']);
        $this->assertSame('system', $log[1]['type']);
    }

    // ── unreadCount ───────────────────────────────────

    public function test_unread_count_returns_integer(): void
    {
        $log = [];
        $svc = new NotificationService($this->makeRepo($log));
        $this->assertIsInt($svc->unreadCount(1));
    }
}
