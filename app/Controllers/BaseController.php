<?php
// =====================================================
// app/Controllers/BaseController.php — الـ Controller الأساسي
// =====================================================

abstract class BaseController {

    protected string $msgType = '';
    protected string $msgText = '';

    // ---- خصائص مشتركة — تُهيّأ في __construct الـ subclass ----
    protected Database $db;
    protected int      $uid = 0;

    // ---- Response Helpers — موحّدة هنا بدل تكرارها في كل controller ----

    protected function ok(string $text, array $extra = []): array {
        return array_merge(['type' => 'success', 'text' => $text], $extra);
    }

    protected function err(string $text, array $extra = []): array {
        return array_merge(['type' => 'error', 'text' => $text], $extra);
    }

    // ---- CSRF ----

    protected function verifyCsrf(): void {
        if (!Auth::verifyCsrf($_POST['csrf_token'] ?? '')) {
            $this->abort(403, 'طلب غير صالح — CSRF token مفقود أو خاطئ');
        }
    }

    // ---- Permission Shortcuts ----

    protected function can(string $permission): bool {
        return Gate::can($permission);
    }

    protected function authorize(string $permission): void {
        Gate::authorize($permission);
    }

    protected function authorizeOwnership(int $ownerId, string $override = ''): void {
        Gate::authorizeOwnership($ownerId, $override);
    }

    // ---- Abort / Redirect ----

    protected function abort(int $code, string $message = ''): never {
        http_response_code($code);
        if ($message) {
            $this->flash('error', $message);
        }
        exit;
    }

    protected function redirect(string $url): never {
        header('Location: ' . $url);
        exit;
    }

    protected function back(): never {
        $ref = $_SERVER['HTTP_REFERER'] ?? '';

        // SECURITY FIX (SEC-003): منع Open Redirect
        // تحقق أن الـ Referer ينتمي لنفس host المنصة
        if ($ref) {
            $refHost = parse_url($ref, PHP_URL_HOST);
            $appHost = parse_url(defined('APP_URL') ? APP_URL : '', PHP_URL_HOST);
            // إذا الـ host مختلف أو غير قابل للتحليل → ارجع للـ home
            if (!$refHost || !$appHost || $refHost !== $appHost) {
                $ref = '/';
            }
        } else {
            $ref = '/';
        }

        $this->redirect($ref);
    }

    // ---- Flash Messages ----

    protected function flash(string $type, string $text): void {
        $_SESSION['_flash'] = ['type' => $type, 'text' => $text];
    }

    protected function getFlash(): array {
        $flash = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);
        return $flash;
    }

    // ---- Input Helpers ----

    protected function input(string $key, mixed $default = ''): mixed {
        return $_POST[$key] ?? $_GET[$key] ?? $default;
    }

    protected function postInt(string $key, int $default = 0): int {
        return (int)($_POST[$key] ?? $default);
    }

    protected function postStr(string $key, int $maxLen = 500): string {
        return Security::sanitizeString($_POST[$key] ?? '', $maxLen);
    }

    protected function postFloat(string $key, float $default = 0.0): float {
        return (float)($_POST[$key] ?? $default);
    }

    protected function isPost(): bool {
        return $_SERVER['REQUEST_METHOD'] === 'POST';
    }

    protected function isGet(): bool {
        return $_SERVER['REQUEST_METHOD'] === 'GET';
    }

    protected function getTab(string $default = 'overview'): string {
        return Security::sanitizeString($_GET['tab'] ?? $default, 50);
    }

    // ---- JSON Response (للـ API) ----

    protected function json(array $data, int $code = 200): never {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }
}
