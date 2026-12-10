<?php
namespace Ruya\Http;

/**
 * ApiResponse — Unified JSON response format
 *
 * All API responses follow this envelope:
 * {
 *   "success": true|false,
 *   "data":    ...,
 *   "meta":    { pagination, timestamp, version },
 *   "error":   "...",    // only on failure
 *   "errors":  {...}     // only on validation failure
 * }
 */
class ApiResponse
{
    private const VERSION = 'v1';

    // ════════════════════════════════════════════
    // Success responses
    // ════════════════════════════════════════════

    public static function ok(mixed $data = null, string $message = '', int $code = 200): never
    {
        http_response_code($code);
        $body = ['success' => true];
        if ($data !== null)  $body['data']    = $data;
        if ($message)        $body['message'] = $message;
        $body['meta'] = self::meta();
        self::send($body);
    }

    public static function created(mixed $data = null, string $message = ''): never
    {
        self::ok($data, $message, 201);
    }

    public static function noContent(): never
    {
        http_response_code(204);
        exit;
    }

    /**
     * Paginated response
     */
    public static function paginated(
        array $items,
        int   $total,
        int   $page,
        int   $perPage,
        mixed $extra = null
    ): never {
        $lastPage = $perPage > 0 ? (int)ceil($total / $perPage) : 1;
        $body = [
            'success' => true,
            'data'    => $items,
            'meta'    => array_merge(self::meta(), [
                'pagination' => [
                    'total'        => $total,
                    'per_page'     => $perPage,
                    'current_page' => $page,
                    'last_page'    => $lastPage,
                    'from'         => $total > 0 ? ($page - 1) * $perPage + 1 : 0,
                    'to'           => min($page * $perPage, $total),
                    'has_next'     => $page < $lastPage,
                    'has_prev'     => $page > 1,
                ],
            ]),
        ];
        if ($extra !== null) $body['extra'] = $extra;
        http_response_code(200);
        self::send($body);
    }

    // ════════════════════════════════════════════
    // Error responses
    // ════════════════════════════════════════════

    public static function error(int $code, string $message, array $errors = []): never
    {
        http_response_code($code);
        $body = [
            'success' => false,
            'code'    => $code,
            'error'   => $message,
            'meta'    => self::meta(),
        ];
        if (!empty($errors)) $body['errors'] = $errors;
        self::send($body);
    }

    public static function unauthorized(string $msg = 'Unauthorized'): never
    {
        self::error(401, $msg);
    }

    public static function forbidden(string $msg = 'Forbidden'): never
    {
        self::error(403, $msg);
    }

    public static function notFound(string $msg = 'Not found'): never
    {
        self::error(404, $msg);
    }

    public static function validation(array $errors, string $msg = 'Validation failed'): never
    {
        self::error(422, $msg, $errors);
    }

    public static function tooManyRequests(int $retryAfter = 60): never
    {
        header("Retry-After: {$retryAfter}");
        self::error(429, 'Too many requests', ['retry_after_seconds' => $retryAfter]);
    }

    public static function serverError(string $msg = 'Internal server error'): never
    {
        self::error(500, $msg);
    }

    public static function methodNotAllowed(array $allowed = []): never
    {
        if ($allowed) header('Allow: ' . implode(', ', $allowed));
        self::error(405, 'Method not allowed', ['allowed_methods' => $allowed]);
    }

    // ════════════════════════════════════════════
    // Internal
    // ════════════════════════════════════════════

    private static function meta(): array
    {
        return [
            'timestamp' => gmdate('c'),
            'version'   => self::VERSION,
        ];
    }

    private static function send(array $body): never
    {
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
