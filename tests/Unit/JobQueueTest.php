<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;
use Ruya\Queue\JobQueue;
use Ruya\Tenant\TenantContext;

class JobQueueTest extends TestCase
{
    public function test_push_returns_bool(): void
    {
        // Without Redis/DB — tests the method signature
        // Real dispatch is integration tested
        $result = TenantContext::withoutScope(static fn (): bool => @JobQueue::push('NonExistentJob', ['test' => 1], 'default'));
        $this->assertIsBool($result);
    }

    public function test_stats_returns_array_with_driver(): void
    {
        $stats = @JobQueue::stats();
        $this->assertIsArray($stats);
        $this->assertArrayHasKey('driver', $stats);
        $this->assertContains($stats['driver'], ['redis', 'database']);
    }

    public function test_process_fails_gracefully_for_missing_class(): void
    {
        $job = [
            'id'       => 'test_' . uniqid(),
            'class'    => 'NonExistentJobClass',
            'payload'  => [],
            'queue'    => 'default',
            'attempts' => 0,
        ];
        // Should return false (not throw)
        $result = @JobQueue::process($job);
        $this->assertFalse($result);
    }

    public function test_promote_delayed_returns_int(): void
    {
        $count = @JobQueue::promoteDelayed();
        $this->assertIsInt($count);
        $this->assertGreaterThanOrEqual(0, $count);
    }

    public function test_dispatch_shorthand_alias(): void
    {
        // dispatch() is alias for push() with queue='default', delay=0
        [$r1, $r2] = TenantContext::withoutScope(static fn (): array => [
            @JobQueue::dispatch('FakeJob', []),
            @JobQueue::push('FakeJob', [], 'default', 0),
        ]);
        $this->assertIsBool($r1);
        $this->assertIsBool($r2);
    }
}
