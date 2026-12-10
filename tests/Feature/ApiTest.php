<?php
namespace Ruya\Tests\Feature;

use Ruya\Tests\Support\TestCase;
use Ruya\Http\ApiResponse;
use Ruya\Http\ApiRequest;

class ApiTest extends TestCase
{
    private function capture(callable $fn): array
    {
        ob_start();
        try { $fn(); } catch (\Throwable) {}
        $raw = ob_get_clean();
        return json_decode($raw ?: '{}', true) ?: [];
    }

    // ── Envelope consistency ───────────────────────
    public function test_all_success_responses_have_success_true(): void
    {
        $ok      = $this->capture(fn() => ApiResponse::ok(['x' => 1]));
        $created = $this->capture(fn() => ApiResponse::created(['id' => 1]));

        $this->assertTrue($ok['success']      ?? false);
        $this->assertTrue($created['success'] ?? false);
    }

    public function test_all_error_responses_have_success_false(): void
    {
        $codes = [
            fn() => ApiResponse::unauthorized(),
            fn() => ApiResponse::forbidden(),
            fn() => ApiResponse::notFound(),
            fn() => ApiResponse::serverError(),
        ];
        foreach ($codes as $fn) {
            $data = $this->capture($fn);
            $this->assertFalse($data['success'] ?? true, 'Expected success=false');
        }
    }

    public function test_all_responses_have_meta(): void
    {
        $ok  = $this->capture(fn() => ApiResponse::ok(null));
        $err = $this->capture(fn() => ApiResponse::error(400, 'bad'));
        $this->assertArrayHasKey('meta', $ok);
        $this->assertArrayHasKey('meta', $err);
    }

    public function test_validation_error_has_errors_key(): void
    {
        $data = $this->capture(
            fn() => ApiResponse::validation(['field' => ['مطلوب']])
        );
        $this->assertArrayHasKey('errors', $data);
        $this->assertSame(['مطلوب'], $data['errors']['field'] ?? []);
    }

    // ── ApiRequest ─────────────────────────────────
    public function test_api_request_reads_get_params(): void
    {
        $_GET['page']     = '3';
        $_GET['per_page'] = '25';
        $req = new ApiRequest();
        $this->assertSame(3, $req->page());
        $this->assertSame(25, $req->perPage());
    }

    public function test_api_request_page_min_is_1(): void
    {
        $_GET['page'] = '-5';
        $req = new ApiRequest();
        $this->assertSame(1, $req->page());
    }

    public function test_api_request_per_page_respects_max(): void
    {
        $_GET['per_page'] = '999';
        $req = new ApiRequest();
        $this->assertSame(50, $req->perPage(50)); // max=50
    }

    public function test_api_request_bool(): void
    {
        $_POST['active'] = '1';
        $req = new ApiRequest();
        $this->assertTrue($req->bool('active'));

        $_POST['active'] = 'false';
        $req2 = new ApiRequest();
        $this->assertFalse($req2->bool('active'));
    }

    public function test_api_request_int(): void
    {
        $_POST['count'] = '42';
        $req = new ApiRequest();
        $this->assertSame(42, $req->int('count'));
    }

    public function test_api_request_str_sanitizes(): void
    {
        $_POST['title'] = '<script>xss</script>Hello';
        $req = new ApiRequest();
        $val = $req->str('title');
        $this->assertStringNotContainsString('<script>', $val);
        $this->assertStringContainsString('Hello', $val);
    }

    public function test_api_request_str_max_length(): void
    {
        $_POST['text'] = str_repeat('a', 1000);
        $req = new ApiRequest();
        $val = $req->str('text', '', 100);
        $this->assertLessThanOrEqual(100, mb_strlen($val));
    }

    public function test_api_request_enum_returns_valid(): void
    {
        $_POST['level'] = 'متوسط';
        $req = new ApiRequest();
        $val = $req->enum('level', ['مبتدئ', 'متوسط', 'متقدم'], 'مبتدئ');
        $this->assertSame('متوسط', $val);
    }

    public function test_api_request_enum_returns_default_for_invalid(): void
    {
        $_POST['level'] = 'invalid';
        $req = new ApiRequest();
        $val = $req->enum('level', ['مبتدئ', 'متوسط', 'متقدم'], 'مبتدئ');
        $this->assertSame('مبتدئ', $val);
    }

    // ── Method detection ───────────────────────────
    public function test_api_request_method_detection(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $req = new ApiRequest();
        $this->assertTrue($req->isPost());
        $this->assertFalse($req->isGet());
        $this->assertSame('POST', $req->method());
    }

    // ── Pagination math ────────────────────────────
    public function test_paginated_last_page_math(): void
    {
        $data = $this->capture(fn() => ApiResponse::paginated([], 100, 1, 20));
        $this->assertSame(5, $data['meta']['pagination']['last_page']);
    }

    public function test_paginated_single_page(): void
    {
        $data = $this->capture(fn() => ApiResponse::paginated([], 5, 1, 20));
        $this->assertSame(1, $data['meta']['pagination']['last_page']);
        $this->assertFalse($data['meta']['pagination']['has_next']);
        $this->assertFalse($data['meta']['pagination']['has_prev']);
    }

    public function test_paginated_from_to_range(): void
    {
        $data = $this->capture(fn() => ApiResponse::paginated([], 50, 2, 10));
        $pg   = $data['meta']['pagination'];
        $this->assertSame(11, $pg['from']);
        $this->assertSame(20, $pg['to']);
    }
}
