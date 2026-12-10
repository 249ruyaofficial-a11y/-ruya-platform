<?php
// =====================================================
// tests/Unit/EventDispatcherTest.php
// =====================================================
namespace Ruya\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ruya\Core\EventDispatcher;

class EventDispatcherTest extends TestCase
{
    protected function setUp(): void
    {
        EventDispatcher::reset();
    }

    public function test_listener_is_called_on_dispatch(): void
    {
        $called = false;
        EventDispatcher::listen('test.event', function() use (&$called) {
            $called = true;
        });

        EventDispatcher::dispatch('test.event');
        $this->assertTrue($called);
    }

    public function test_listener_receives_data(): void
    {
        $received = [];
        EventDispatcher::listen('test.data', function(array $data) use (&$received) {
            $received = $data;
        });

        EventDispatcher::dispatch('test.data', ['foo' => 'bar', 'num' => 42]);
        $this->assertSame('bar', $received['foo']);
        $this->assertSame(42,    $received['num']);
    }

    public function test_wildcard_matches_multiple_events(): void
    {
        $log = [];
        EventDispatcher::listen('user.*', function(array $data, string $event) use (&$log) {
            $log[] = $event;
        });

        EventDispatcher::dispatch('user.login',  ['user_id' => 1]);
        EventDispatcher::dispatch('user.logout', ['user_id' => 1]);
        EventDispatcher::dispatch('course.created'); // لا يجب أن يُطابق

        $this->assertCount(2, $log);
        $this->assertContains('user.login',  $log);
        $this->assertContains('user.logout', $log);
    }

    public function test_priority_ordering(): void
    {
        $order = [];
        EventDispatcher::listen('ordered', function() use (&$order) { $order[] = 'low'; },  priority: 1);
        EventDispatcher::listen('ordered', function() use (&$order) { $order[] = 'high'; }, priority: 10);
        EventDispatcher::listen('ordered', function() use (&$order) { $order[] = 'mid'; },  priority: 5);

        EventDispatcher::dispatch('ordered');
        $this->assertSame(['high', 'mid', 'low'], $order);
    }

    public function test_halt_stops_after_first_non_null(): void
    {
        EventDispatcher::listen('halt.test', fn() => null,    priority: 10);
        EventDispatcher::listen('halt.test', fn() => 'stop',  priority: 5);
        EventDispatcher::listen('halt.test', fn() => 'never', priority: 0);

        $result = EventDispatcher::dispatch('halt.test', [], halt: true);
        $this->assertSame('stop', $result);
    }

    public function test_listener_exception_does_not_break_dispatch(): void
    {
        $secondCalled = false;
        EventDispatcher::listen('safe.event', function() {
            throw new \RuntimeException('listener error');
        }, priority: 10);
        EventDispatcher::listen('safe.event', function() use (&$secondCalled) {
            $secondCalled = true;
        }, priority: 0);

        EventDispatcher::dispatch('safe.event');
        $this->assertTrue($secondCalled, 'Second listener must still run after first throws');
    }

    public function test_forget_removes_all_listeners_for_event(): void
    {
        $called = false;
        EventDispatcher::listen('forget.me', fn() => $called = true);
        EventDispatcher::forget('forget.me');
        EventDispatcher::dispatch('forget.me');

        $this->assertFalse($called);
    }

    public function test_has_listeners_returns_correct_value(): void
    {
        $this->assertFalse(EventDispatcher::hasListeners('no.listeners'));

        EventDispatcher::listen('yes.listeners', fn() => null);
        $this->assertTrue(EventDispatcher::hasListeners('yes.listeners'));
    }

    public function test_max_depth_guard(): void
    {
        // Listener يُطلق نفس الحدث → infinite loop
        EventDispatcher::listen('recursive', function() {
            EventDispatcher::dispatch('recursive');
        });

        // يجب ألا يُسبب Stack Overflow
        EventDispatcher::dispatch('recursive');
        $this->assertTrue(true, 'Max depth guard prevented infinite recursion');
    }

    public function test_dispatch_all_returns_all_results(): void
    {
        EventDispatcher::listen('collect', fn() => 'a', priority: 10);
        EventDispatcher::listen('collect', fn() => 'b', priority: 5);
        EventDispatcher::listen('collect', fn() => 'c', priority: 0);

        $results = EventDispatcher::dispatchAll('collect');
        $this->assertSame(['a', 'b', 'c'], $results);
    }
}
