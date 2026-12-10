<?php
namespace Ruya\Http;

/**
 * ApiMiddleware — Reusable middleware checks for API endpoints
 */
class ApiMiddleware
{
    /**
     * Enforce role — abort 403 if not matching
     */
    public static function requireRole(int ...$roles): void
    {
        $current = (int)($_SESSION['role_id'] ?? 0);
        if (!in_array($current, $roles)) {
            ApiResponse::forbidden('ليس لديك صلاحية للوصول لهذا المورد');
        }
    }

    /**
     * Require specific permissions via Gate
     */
    public static function can(string ...$permissions): void
    {
        foreach ($permissions as $perm) {
            if (!\Gate::can($perm)) {
                ApiResponse::forbidden("ليس لديك صلاحية: {$perm}");
            }
        }
    }

    /**
     * Per-endpoint rate limiting — different limits per action
     * Returns remaining attempts
     */
    public static function throttle(string $type, ?int $userId = null): int
    {
        $extra = $userId ? (string)$userId : '';
        $key   = \RateLimiter::buildEndpointKey($type, $extra);
        $rl    = \RateLimiter::check($key, $type);

        if ($rl['locked']) {
            ApiResponse::tooManyRequests((int)($rl['retry'] ?? 60));
        }

        return (int)($rl['attempts'] ?? 0);
    }

    /**
     * Verify CSRF for browser-initiated API calls (cookie-based auth)
     */
    public static function verifyCsrf(): void
    {
        // Skip if using Bearer token (API clients)
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (str_starts_with($authHeader, 'Bearer ')) return;

        $token    = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? '');
        $expected = $_SESSION['csrf_token'] ?? '';
        if (!$token || !$expected || !hash_equals($expected, $token)) {
            ApiResponse::error(419, 'CSRF token mismatch');
        }
    }

    /**
     * Enforce JSON Content-Type on write requests
     */
    public static function requireJson(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? '');
        if (in_array($method, ['POST', 'PUT', 'PATCH'])) {
            $ct = $_SERVER['CONTENT_TYPE'] ?? '';
            if (!str_contains($ct, 'application/json') && !str_contains($ct, 'multipart/form-data')) {
                ApiResponse::error(415, 'Content-Type must be application/json');
            }
        }
    }

    /**
     * Validate and return entity owned by current user — abort 404/403 if not
     */
    public static function ownerOrAdmin(
        \Database $db,
        string    $table,
        string    $idCol,
        int       $id,
        string    $ownerCol = 'user_id'
    ): array {
        $row = $db->fetchOne("SELECT * FROM {$table} WHERE {$idCol}=?", 'i', $id);
        if (!$row) ApiResponse::notFound();

        $uid  = (int)($_SESSION['user_id'] ?? 0);
        $role = (int)($_SESSION['role_id'] ?? 0);

        if ((int)($row[$ownerCol] ?? 0) !== $uid && !in_array($role, [ROLE_ADMIN, ROLE_OWNER])) {
            ApiResponse::forbidden('ليس لديك صلاحية على هذا المورد');
        }

        return $row;
    }
}
