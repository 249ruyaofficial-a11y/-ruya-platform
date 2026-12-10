<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;

class ValidatorTest extends TestCase
{
    // ── Email ──────────────────────────────────────
    public function test_email_validation_valid(): void
    {
        $this->assertTrue(\Validator::isEmail('user@example.com'));
        $this->assertTrue(\Validator::isEmail('user+tag@sub.domain.org'));
    }

    public function test_email_validation_invalid(): void
    {
        $this->assertFalse(\Validator::isEmail('not-an-email'));
        $this->assertFalse(\Validator::isEmail(''));
        $this->assertFalse(\Validator::isEmail('@domain.com'));
        $this->assertFalse(\Validator::isEmail('user@'));
    }

    // ── Required ───────────────────────────────────
    public function test_required_field_valid(): void
    {
        $this->assertTrue(\Validator::isPresent('hello'));
        $this->assertTrue(\Validator::isPresent('0'));
    }

    public function test_required_field_invalid(): void
    {
        $this->assertFalse(\Validator::isPresent(''));
        $this->assertFalse(\Validator::isPresent('   '));
        $this->assertFalse(\Validator::isPresent(null));
    }

    // ── make() + rules ──────────────────────────────
    public function test_make_passes_valid_input(): void
    {
        $v = \Validator::make(
            ['email' => 'a@b.com', 'name' => 'Zakaria'],
            ['email' => 'required|email', 'name' => 'required|min:2']
        );
        $this->assertFalse($v->fails());
        $this->assertEmpty($v->errors());
    }

    public function test_make_fails_missing_required(): void
    {
        $v = \Validator::make([], ['name' => 'required']);
        $this->assertTrue($v->fails());
        $this->assertNotEmpty($v->errors()['name'] ?? []);
    }

    public function test_make_fails_short_min(): void
    {
        $v = \Validator::make(['name' => 'a'], ['name' => 'required|min:3']);
        $this->assertTrue($v->fails());
    }

    public function test_make_fails_over_max(): void
    {
        $v = \Validator::make(['name' => str_repeat('a', 101)], ['name' => 'max:100']);
        $this->assertTrue($v->fails());
    }

    public function test_make_email_rule(): void
    {
        $v = \Validator::make(['e' => 'bad'], ['e' => 'email']);
        $this->assertTrue($v->fails());
    }

    public function test_make_numeric_rule(): void
    {
        $v = \Validator::make(['price' => 'abc'], ['price' => 'numeric']);
        $this->assertTrue($v->fails());

        $v2 = \Validator::make(['price' => '99.5'], ['price' => 'numeric']);
        $this->assertFalse($v2->fails());
    }

    public function test_make_in_rule(): void
    {
        $v = \Validator::make(['level' => 'expert'], ['level' => 'in:مبتدئ,متوسط,متقدم']);
        $this->assertTrue($v->fails());

        $v2 = \Validator::make(['level' => 'متوسط'], ['level' => 'in:مبتدئ,متوسط,متقدم']);
        $this->assertFalse($v2->fails());
    }

    public function test_make_between_rule(): void
    {
        $v = \Validator::make(['score' => '150'], ['score' => 'between:0,100']);
        $this->assertTrue($v->fails());

        $v2 = \Validator::make(['score' => '75'], ['score' => 'between:0,100']);
        $this->assertFalse($v2->fails());
    }

    public function test_phone_rule_valid(): void
    {
        $v = \Validator::make(['phone' => '+966501234567'], ['phone' => 'phone']);
        $this->assertFalse($v->fails());
    }

    public function test_phone_rule_invalid(): void
    {
        $v = \Validator::make(['phone' => 'abc'], ['phone' => 'phone']);
        $this->assertTrue($v->fails());
    }

    public function test_first_error_returns_string(): void
    {
        $v = \Validator::make([], ['name' => 'required', 'email' => 'required']);
        $this->assertTrue($v->fails());
        $this->assertIsString($v->firstError());
        $this->assertNotEmpty($v->firstError());
    }

    // ── Chaining API ───────────────────────────────
    public function test_chain_required(): void
    {
        $v = (new \Validator(['name' => '']))->required('name', 'الاسم');
        $this->assertNotEmpty($v->errors()['name'] ?? []);
    }

    public function test_chain_email(): void
    {
        $v = (new \Validator(['e' => 'bad']))->email('e');
        $this->assertNotEmpty($v->errors()['e'] ?? []);
    }

    public function test_chain_max(): void
    {
        $v = (new \Validator(['t' => str_repeat('x', 10)]))->max('t', 5);
        $this->assertNotEmpty($v->errors()['t'] ?? []);
    }

    public function test_chain_get(): void
    {
        $v = new \Validator(['name' => 'Zakaria']);
        $this->assertSame('Zakaria', $v->get('name'));
        $this->assertSame('default', $v->get('missing', 'default'));
    }
}
