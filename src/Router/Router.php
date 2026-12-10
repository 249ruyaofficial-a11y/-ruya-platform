<?php
namespace Ruya\Router;

/**
 * Central Router — maps URI patterns to controllers/actions
 * Replaces direct PHP page access pattern
 */
class Router
{
    private array $routes = [];
    private array $middleware = [];
    private static ?Router $instance = null;

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function get(string $pattern, callable|array $handler, array $middleware = []): self
    {
        return $this->addRoute('GET', $pattern, $handler, $middleware);
    }

    public function post(string $pattern, callable|array $handler, array $middleware = []): self
    {
        return $this->addRoute('POST', $pattern, $handler, $middleware);
    }

    public function any(string $pattern, callable|array $handler, array $middleware = []): self
    {
        return $this->addRoute('ANY', $pattern, $handler, $middleware);
    }

    private function addRoute(string $method, string $pattern, callable|array $handler, array $mw): self
    {
        $this->routes[] = compact('method', 'pattern', 'handler', 'mw');
        return $this;
    }

    public function dispatch(): void
    {
        $uri    = strtok($_SERVER['REQUEST_URI'] ?? '/', '?');
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        // Strip base path if running in subdirectory
        $basePath = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
        if ($basePath && str_starts_with($uri, $basePath)) {
            $uri = substr($uri, strlen($basePath));
        }
        $uri = '/' . ltrim($uri ?: '/', '/');

        foreach ($this->routes as $route) {
            if ($route['method'] !== 'ANY' && $route['method'] !== $method) continue;

            $params = $this->match($route['pattern'], $uri);
            if ($params === null) continue;

            // Run middleware
            foreach ($route['mw'] as $mwName) {
                $this->runMiddleware($mwName);
            }

            // Invoke handler
            $this->invoke($route['handler'], $params);
            return;
        }

        // 404
        http_response_code(404);
        if (str_starts_with($uri, '/api/')) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'code' => 404, 'error' => 'Endpoint not found']);
        } else {
            include __DIR__ . '/../../views/404.php';
        }
    }

    private function match(string $pattern, string $uri): ?array
    {
        // Convert {param} to regex groups
        $regex = preg_replace('/\{(\w+)\}/', '(?P<$1>[^/]+)', $pattern);
        $regex = '#^' . $regex . '$#';

        if (!preg_match($regex, $uri, $matches)) {
            return null;
        }

        return array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
    }

    private function invoke(callable|array $handler, array $params): void
    {
        if (is_callable($handler)) {
            $handler($params);
            return;
        }
        [$class, $action] = $handler;
        $controller = new $class();
        $controller->$action($params);
    }

    private function runMiddleware(string $name): void
    {
        match($name) {
            'auth'        => \Ruya\Core\Middleware::requireLogin(),
            'admin'       => \Ruya\Core\Middleware::forAdmin(),
            'teacher'     => \Ruya\Core\Middleware::forTeacher(),
            'student'     => \Ruya\Core\Middleware::forStudent(),
            'institution' => \Ruya\Core\Middleware::forInstitution(),
            default       => null,
        };
    }
}
