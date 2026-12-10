<?php
namespace Ruya\Http;

/**
 * ApiRequest — Typed input parsing + validation for API endpoints
 */
class ApiRequest
{
    private array $data;
    private array $query;
    private string $method;
    private array $errors = [];
    private array $files  = [];

    public function __construct()
    {
        $this->method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $this->query  = $_GET;
        $this->files  = $_FILES;

        // Parse body
        $raw = file_get_contents('php://input');
        $ct  = $_SERVER['CONTENT_TYPE'] ?? '';

        if ($raw && str_contains($ct, 'application/json')) {
            $decoded    = json_decode($raw, true);
            $this->data = is_array($decoded) ? $decoded : [];
        } else {
            // multipart/form-data أو application/x-www-form-urlencoded
            $this->data = $_POST;
        }
    }

    // ---- HTTP method ----

    public function method(): string { return $this->method; }
    public function isGet(): bool    { return $this->method === 'GET'; }
    public function isPost(): bool   { return $this->method === 'POST'; }
    public function isPut(): bool    { return $this->method === 'PUT'; }
    public function isDelete(): bool { return $this->method === 'DELETE'; }

    public function requireMethod(string ...$methods): void
    {
        if (!in_array($this->method, array_map('strtoupper', $methods))) {
            ApiResponse::methodNotAllowed($methods);
        }
    }

    // ---- Query params ----

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function queryInt(string $key, int $default = 0): int
    {
        return (int)($this->query[$key] ?? $default);
    }

    public function queryStr(string $key, string $default = '', int $maxLen = 200): string
    {
        return \Security::sanitizeString($this->query[$key] ?? $default, $maxLen);
    }

    public function page(): int    { return max(1, $this->queryInt('page', 1)); }
    public function perPage(int $max = 50, int $default = 20): int
    {
        return min($max, max(1, $this->queryInt('per_page', $default)));
    }

    // ---- Body params ----

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function str(string $key, string $default = '', int $maxLen = 500): string
    {
        return \Security::sanitizeString((string)($this->data[$key] ?? $default), $maxLen);
    }

    public function int(string $key, int $default = 0): int
    {
        return (int)($this->data[$key] ?? $default);
    }

    public function float(string $key, float $default = 0.0): float
    {
        return (float)($this->data[$key] ?? $default);
    }

    public function bool(string $key, bool $default = false): bool
    {
        $v = $this->data[$key] ?? $default;
        if (is_bool($v)) return $v;
        return in_array($v, [1, '1', 'true', 'yes', 'on'], true);
    }

    public function all(): array { return $this->data; }

    // ---- File uploads ----

    /**
     * جلب ملف مرفوع — يتحقق من وجوده وعدم وجود خطأ في الرفع
     */
    public function file(string $key): ?array
    {
        $f = $this->files[$key] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return null;
        }
        return $f;
    }

    /**
     * هل يوجد ملف مرفوع بدون خطأ؟
     */
    public function hasFile(string $key): bool
    {
        return $this->file($key) !== null;
    }

    // ---- Validation ----

    public function validate(array $rules): self
    {
        $v = \Validator::make($this->data, $rules);
        if ($v->fails()) {
            ApiResponse::validation($v->errors(), $v->firstError());
        }
        return $this;
    }

    public function enum(string $key, array $allowed, mixed $default = null): mixed
    {
        $val = $this->data[$key] ?? $default;
        return in_array($val, $allowed, true) ? $val : $default;
    }
}
