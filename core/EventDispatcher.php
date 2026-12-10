<?php
// =====================================================
// core/EventDispatcher.php — نظام الأحداث المحلي
//
// استخدام بسيط:
//   EventDispatcher::listen('user.login', fn($data) => ...);
//   EventDispatcher::dispatch('user.login', ['user_id' => 1]);
//
// Wildcard:
//   EventDispatcher::listen('user.*', fn($event, $data) => ...);
//
// Priority (أعلى رقم = تُنفَّذ أولاً):
//   EventDispatcher::listen('user.login', $fn, priority: 10);
// =====================================================
namespace Ruya\Core;

class EventDispatcher
{
    /** @var array<string, array<array{callable, int}>> */
    private static array $listeners = [];

    /** لمنع infinite loops */
    private static int $depth = 0;
    private const MAX_DEPTH = 10;

    // ─── Registration ────────────────────────────────

    /**
     * تسجيل listener لحدث ما.
     *
     * @param string   $event    اسم الحدث، يدعم wildcard بـ * (مثل 'user.*')
     * @param callable $listener دالة تستقبل (array $data, string $event)
     * @param int      $priority أعلى رقم يُنفَّذ أولاً (افتراضي: 0)
     */
    public static function listen(string $event, callable $listener, int $priority = 0): void
    {
        self::$listeners[$event][] = [$listener, $priority];
        // ترتيب حسب الأولوية (descending)
        usort(self::$listeners[$event], fn($a, $b) => $b[1] <=> $a[1]);
    }

    /**
     * إلغاء تسجيل listener واحد أو كل listeners لحدث.
     */
    public static function forget(string $event, ?callable $listener = null): void
    {
        if ($listener === null) {
            unset(self::$listeners[$event]);
            return;
        }
        self::$listeners[$event] = array_filter(
            self::$listeners[$event] ?? [],
            fn($item) => $item[0] !== $listener
        );
    }

    /**
     * إعادة ضبط كل الـ listeners (مفيد في الاختبارات).
     */
    public static function reset(): void
    {
        self::$listeners = [];
        self::$depth     = 0;
    }

    // ─── Dispatching ─────────────────────────────────

    /**
     * إطلاق حدث وتنفيذ كل listeners المطابقة.
     *
     * @param string $event اسم الحدث
     * @param array  $data  البيانات المُرسَلة للـ listeners
     * @param bool   $halt  إذا true: يتوقف عند أول listener تُعيد قيمة non-null
     * @return mixed|null نتيجة أول listener أعادت قيمة (في halt mode) أو null
     */
    public static function dispatch(string $event, array $data = [], bool $halt = false): mixed
    {
        if (self::$depth >= self::MAX_DEPTH) {
            Logger::warning('EventDispatcher: max depth reached', ['event' => $event]);
            return null;
        }

        self::$depth++;
        try {
            foreach (self::resolveListeners($event) as [$listener]) {
                try {
                    $result = $listener($data, $event);
                    if ($halt && $result !== null) {
                        return $result;
                    }
                } catch (\Throwable $e) {
                    Logger::error('EventDispatcher: listener threw exception', [
                        'event'   => $event,
                        'error'   => $e->getMessage(),
                        'file'    => $e->getFile(),
                        'line'    => $e->getLine(),
                    ]);
                    // لا نُوقف الـ dispatch بسبب listener واحد فاشل
                }
            }
        } finally {
            self::$depth--;
        }

        return null;
    }

    /**
     * Dispatch مع await: يُعيد مصفوفة نتائج كل الـ listeners.
     */
    public static function dispatchAll(string $event, array $data = []): array
    {
        $results = [];
        foreach (self::resolveListeners($event) as [$listener]) {
            try {
                $results[] = $listener($data, $event);
            } catch (\Throwable $e) {
                Logger::warning('EventDispatcher: listener error in dispatchAll', [
                    'event' => $event, 'error' => $e->getMessage(),
                ]);
                $results[] = null;
            }
        }
        return $results;
    }

    /**
     * هل يوجد listener مسجّل لهذا الحدث؟
     */
    public static function hasListeners(string $event): bool
    {
        return !empty(self::resolveListeners($event));
    }

    // ─── Internals ───────────────────────────────────

    /**
     * يجمع كل listeners المطابقة للحدث بما فيها wildcard patterns.
     *
     * @return array<array{callable, int}>
     */
    private static function resolveListeners(string $event): array
    {
        $matched = [];

        foreach (self::$listeners as $pattern => $items) {
            if (self::matches($pattern, $event)) {
                foreach ($items as $item) {
                    $matched[] = $item;
                }
            }
        }

        // ترتيب نهائي حسب الأولوية عبر جميع الـ patterns
        usort($matched, fn($a, $b) => $b[1] <=> $a[1]);

        return $matched;
    }

    /**
     * يتحقق من تطابق pattern مع اسم الحدث.
     * يدعم wildcard بـ * فقط في آخر segment.
     * مثال: 'user.*' يطابق 'user.login' و 'user.logout'
     */
    private static function matches(string $pattern, string $event): bool
    {
        if ($pattern === $event) return true;

        // تحويل wildcard إلى regex
        $regex = '/^' . str_replace(
            ['.', '*'],
            ['\\.', '[^.]+'],
            $pattern
        ) . '$/';

        return (bool) preg_match($regex, $event);
    }
}
