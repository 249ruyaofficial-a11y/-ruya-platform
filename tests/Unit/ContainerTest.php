<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;
use Ruya\Container\Container;

class ContainerTest extends TestCase
{
    private Container $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = new \ReflectionClass(Container::class)
            ->newInstanceWithoutConstructor();
        // reset state
        $this->c->flush();
    }

    // ── Basic binding ──────────────────────────────────

    public function test_make_resolves_concrete_class(): void
    {
        $obj = $this->c->make(\stdClass::class);
        $this->assertInstanceOf(\stdClass::class, $obj);
    }

    public function test_bind_interface_to_concrete(): void
    {
        $this->c->bind(TestInterface::class, TestConcrete::class);
        $obj = $this->c->make(TestInterface::class);
        $this->assertInstanceOf(TestConcrete::class, $obj);
    }

    public function test_bind_to_factory_callable(): void
    {
        $this->c->bind('custom', fn($c) => new \stdClass());
        $obj = $this->c->make('custom');
        $this->assertInstanceOf(\stdClass::class, $obj);
    }

    // ── Singleton ──────────────────────────────────────

    public function test_singleton_returns_same_instance(): void
    {
        $this->c->singleton(TestConcrete::class);
        $a = $this->c->make(TestConcrete::class);
        $b = $this->c->make(TestConcrete::class);
        $this->assertSame($a, $b, 'Singleton يجب أن يُعيد نفس الـ instance');
    }

    public function test_non_singleton_returns_new_instances(): void
    {
        $this->c->bind(TestConcrete::class);
        $a = $this->c->make(TestConcrete::class);
        $b = $this->c->make(TestConcrete::class);
        $this->assertNotSame($a, $b, 'غير singleton يجب أن يُنشئ instance جديد');
    }

    // ── instance() ────────────────────────────────────

    public function test_registered_instance_returned_directly(): void
    {
        $obj = new \stdClass();
        $this->c->instance('my.object', $obj);
        $this->assertSame($obj, $this->c->make('my.object'));
    }

    // ── has() ─────────────────────────────────────────

    public function test_has_returns_true_for_bound(): void
    {
        $this->c->bind('test.key', TestConcrete::class);
        $this->assertTrue($this->c->has('test.key'));
    }

    public function test_has_returns_true_for_existing_class(): void
    {
        $this->assertTrue($this->c->has(\stdClass::class));
    }

    public function test_has_returns_false_for_unbound(): void
    {
        $this->assertFalse($this->c->has('NonExistentClass99999'));
    }

    // ── Auto-wiring ────────────────────────────────────

    public function test_auto_wires_constructor_dependencies(): void
    {
        $this->c->bind(TestDep::class);
        $this->c->bind(TestWithDep::class);
        $obj = $this->c->make(TestWithDep::class);
        $this->assertInstanceOf(TestWithDep::class, $obj);
        $this->assertInstanceOf(TestDep::class, $obj->dep);
    }

    // ── flush() ───────────────────────────────────────

    public function test_flush_clears_all_bindings(): void
    {
        $this->c->singleton(TestConcrete::class);
        $this->c->make(TestConcrete::class);
        $this->c->flush();
        $this->assertFalse($this->c->has('test.key'));
    }

    // ── Error handling ─────────────────────────────────

    public function test_make_throws_for_unknown_class(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->c->make('ClassThatDoesNotExist99999');
    }
}

// ── Test Stubs ─────────────────────────────────────────
interface TestInterface {}
class TestConcrete implements TestInterface {}
class TestDep {}
class TestWithDep {
    public TestDep $dep;
    public function __construct(TestDep $dep) { $this->dep = $dep; }
}
