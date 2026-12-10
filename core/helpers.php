<?php
// =====================================================
// core/helpers.php — Global helper functions
//
// FIX (Architecture): الملف يجمع global functions فقط.
// الدوال ذات الـ namespace انتقلت لـ Ruya\Core\Helpers
// التي تُوفّر نفس الوظيفة بشكل type-safe ومُختبَر.
//
// Auto-loaded via composer.autoload.files
// =====================================================

// ─── env() ────────────────────────────────────────────
if (!function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        $val = $_ENV[$key] ?? getenv($key);
        if ($val === false) return $default;
        return match(strtolower((string)$val)) {
            'true',  '(true)'  => true,
            'false', '(false)' => false,
            'null',  '(null)'  => null,
            'empty', ''        => $default,
            default            => $val,
        };
    }
}

// ─── config() ─────────────────────────────────────────
if (!function_exists('config')) {
    function config(string $key, mixed $default = null): mixed
    {
        $const = strtoupper(str_replace('.', '_', $key));
        return defined($const) ? constant($const) : $default;
    }
}

// ─── e() — HTML escape ────────────────────────────────
if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}

// ─── url() / asset() ──────────────────────────────────
if (!function_exists('url')) {
    function url(string $path = ''): string
    {
        return rtrim(defined('APP_URL') ? APP_URL : '', '/') . '/' . ltrim($path, '/');
    }
}

if (!function_exists('asset')) {
    function asset(string $path): string
    {
        return url($path) . '?v=' . (defined('APP_VERSION') ? APP_VERSION : '1');
    }
}

// ─── redirect() — مع حماية Open Redirect ─────────────
if (!function_exists('redirect')) {
    /**
     * إعادة التوجيه الآمنة.
     * إذا كان الـ $url خارجياً (host مختلف)، يُوجَّه إلى '/'
     * إلا إذا تم التصريح بـ $allowExternal = true.
     */
    function redirect(string $url, int $code = 302, bool $allowExternal = false): never
    {
        if (!$allowExternal && $url !== '' && !str_starts_with($url, '/')) {
            $appHost = parse_url(defined('APP_URL') ? APP_URL : '', PHP_URL_HOST);
            $urlHost = parse_url($url, PHP_URL_HOST);
            if ($urlHost && $appHost && $urlHost !== $appHost) {
                $url = '/'; // رفض الـ external redirect
            }
        }
        header("Location: {$url}", true, $code);
        exit;
    }
}

// ─── abort() ──────────────────────────────────────────
if (!function_exists('abort')) {
    function abort(int $code, string $message = ''): never
    {
        http_response_code($code);
        // لا نكشف رسائل خطأ تفصيلية في production
        if (defined('APP_ENV') && APP_ENV === 'production') {
            exit;
        }
        exit(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));
    }
}

// ─── now() ────────────────────────────────────────────
if (!function_exists('now')) {
    function now(): \DateTimeImmutable
    {
        $tz = defined('DB_TIMEZONE') ? DB_TIMEZONE : 'UTC';
        return new \DateTimeImmutable('now', new \DateTimeZone($tz));
    }
}

// ─── csrf_field() ─────────────────────────────────────
if (!function_exists('csrf_field')) {
    function csrf_field(): string
    {
        $token = \Auth::csrfToken();
        $safe  = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');
        return "<input type=\"hidden\" name=\"csrf_token\" value=\"{$safe}\">";
    }
}

// ─── dd() — Debug dump (dev only) ────────────────────
if (!function_exists('dd')) {
    function dd(mixed ...$vars): never
    {
        if (defined('APP_ENV') && APP_ENV === 'production') exit;
        echo '<pre style="background:#1e1e1e;color:#d4d4d4;padding:1rem;border-radius:8px;">';
        foreach ($vars as $v) {
            var_dump($v);
        }
        echo '</pre>';
        exit;
    }
}

// ─── class_namespace() — دالة مساعدة لـ DI Container ─
// تُحوّل 'Ruya\App\Services\CourseService' → path قابل للـ require
if (!function_exists('class_to_path')) {
    function class_to_path(string $class, string $root = ''): string
    {
        $root = $root ?: (defined('RUYA_ROOT') ? RUYA_ROOT : dirname(__DIR__));
        $rel  = str_replace(['Ruya\\', '\\'], ['', '/'], $class) . '.php';
        return rtrim($root, '/') . '/' . $rel;
    }
}

