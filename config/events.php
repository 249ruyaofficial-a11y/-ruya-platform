<?php
// =====================================================
// config/events.php — Event Service Provider
//
// مكان واحد لتسجيل جميع الـ listeners.
// يُحمَّل في bootstrap.php مرة واحدة لكل request.
//
// الإضافة في bootstrap.php:
//   require_once RUYA_ROOT . '/config/events.php';
// =====================================================

use Ruya\Core\EventDispatcher;
use Ruya\Core\Logger;
use Ruya\App\Services\AuditService;

// ─── user.login ──────────────────────────────────────

EventDispatcher::listen('user.login', function (array $data): void {
    // 1. تسجيل في audit trail
    try {
        AuditService::log('auth.login', 'users', $data['user_id'] ?? null, [
            'ip'      => $data['ip']      ?? '',
            'via_2fa' => $data['via_2fa'] ?? false,
        ]);
    } catch (\Throwable $e) {
        Logger::warning('audit listener failed on user.login', ['error' => $e->getMessage()]);
    }
}, priority: 10);

EventDispatcher::listen('user.login', function (array $data): void {
    // 2. تسجيل في activity_log (كان hardcoded في Auth::doLogin)
    // نُبقيه هنا أيضاً لضمان وجود سجلين منفصلين
    Logger::info('user.login event', [
        'user_id' => $data['user_id'] ?? null,
        'ip'      => $data['ip']      ?? '',
    ]);
}, priority: 0);

// ─── user.logout ─────────────────────────────────────

EventDispatcher::listen('user.logout', function (array $data): void {
    try {
        AuditService::log('auth.logout', 'users', $data['user_id'] ?? null);
    } catch (\Throwable $e) {
        Logger::warning('audit listener failed on user.logout', ['error' => $e->getMessage()]);
    }
});

// ─── course.created ──────────────────────────────────

EventDispatcher::listen('course.created', function (array $data): void {
    // إشعار مدير المؤسسة بإضافة كورس جديد
    try {
        if (!empty($data['institution_id'])) {
            \Ruya\Core\Notify::sendToRole(
                'institution_admin',
                "📚 كورس جديد: {$data['title']}",
                "أضاف المعلم #{$data['instructor_id']} كورساً جديداً بانتظار المراجعة.",
                'info',
                (int) $data['institution_id']
            );
        }
    } catch (\Throwable $e) {
        Logger::warning('notify listener failed on course.created', ['error' => $e->getMessage()]);
    }
});

EventDispatcher::listen('course.created', function (array $data): void {
    // Audit trail
    try {
        AuditService::log('course.create', 'courses', $data['course_id'] ?? null, [
            'instructor_id' => $data['instructor_id'] ?? null,
            'title'         => $data['title']          ?? '',
        ]);
    } catch (\Throwable $e) {
        Logger::warning('audit listener failed on course.created', ['error' => $e->getMessage()]);
    }
});

// ─── course.enrolled ─────────────────────────────────

EventDispatcher::listen('course.enrolled', function (array $data): void {
    // إشعار الطالب
    try {
        \Ruya\Core\Notify::send(
            (int)($data['student_id'] ?? 0),
            "✅ تم تسجيلك في {$data['course_title']}",
            '',
            'success'
        );
    } catch (\Throwable $e) {
        Logger::warning('notify listener failed on course.enrolled', ['error' => $e->getMessage()]);
    }
});

EventDispatcher::listen('course.enrolled', function (array $data): void {
    try {
        AuditService::log('course.enroll', 'courses', $data['course_id'] ?? null, [
            'student_id' => $data['student_id'] ?? null,
        ]);
    } catch (\Throwable $e) {
        Logger::warning('audit listener failed on course.enrolled', ['error' => $e->getMessage()]);
    }
});

// ─── exam.submitted ──────────────────────────────────

EventDispatcher::listen('exam.submitted', function (array $data): void {
    if (!empty($data['passed'])) {
        // إشعار بالنجاح
        try {
            \Ruya\Core\Notify::send(
                (int)($data['student_id'] ?? 0),
                "🏆 اجتزت الاختبار بنجاح!",
                "حصلت على {$data['percentage']}%",
                'success'
            );
        } catch (\Throwable $e) {
            Logger::warning('notify listener failed on exam.submitted', ['error' => $e->getMessage()]);
        }
    }
});

EventDispatcher::listen('exam.submitted', function (array $data): void {
    try {
        AuditService::log('exam.submit', 'quiz_attempts', $data['attempt_id'] ?? null, [
            'student_id' => $data['student_id'] ?? null,
            'quiz_id'    => $data['quiz_id']    ?? null,
            'passed'     => $data['passed']     ?? false,
            'percentage' => $data['percentage'] ?? 0,
        ]);
    } catch (\Throwable $e) {
        Logger::warning('audit listener failed on exam.submitted', ['error' => $e->getMessage()]);
    }
});

// ─── institution.created ─────────────────────────────

EventDispatcher::listen('institution.created', function (array $data): void {
    try {
        AuditService::log('institution.create', 'institutions', $data['institution_id'] ?? null, [
            'name'  => $data['name']  ?? '',
            'email' => $data['email'] ?? '',
        ]);
    } catch (\Throwable $e) {
        Logger::warning('audit listener failed on institution.created', ['error' => $e->getMessage()]);
    }
});

// ─── Wildcard: تسجيل كل الأحداث في log level debug ──

if (defined('APP_ENV') && APP_ENV !== 'production') {
    EventDispatcher::listen('*', function (array $data, string $event): void {
        Logger::debug("Event dispatched: {$event}", array_keys($data));
    }, priority: -99);
}
