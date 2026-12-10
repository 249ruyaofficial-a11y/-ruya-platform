<?php
// =====================================================
// src/Container/Container.php — Lightweight DI Container
// =====================================================
namespace Ruya\Container;

class Container
{
    private static ?Container $instance = null;
    private array $bindings   = [];
    private array $singletons = [];
    private array $instances  = [];

    private function __construct() {}

    public static function getInstance(): static
    {
        return static::$instance ??= new static();
    }

    public function bind(string $abstract, string|callable|null $concrete = null): static
    {
        $this->bindings[$abstract] = $concrete ?? $abstract;
        return $this;
    }

    public function singleton(string $abstract, string|callable|null $concrete = null): static
    {
        $this->bindings[$abstract]   = $concrete ?? $abstract;
        $this->singletons[$abstract] = true;
        return $this;
    }

    public function instance(string $abstract, object $instance): static
    {
        $this->instances[$abstract] = $instance;
        return $this;
    }

    public function make(string $abstract, array $params = []): object
    {
        if (isset($this->instances[$abstract])) {
            return $this->instances[$abstract];
        }

        $sKey = "_s_{$abstract}";
        if (isset($this->singletons[$abstract]) && isset($this->instances[$sKey])) {
            return $this->instances[$sKey];
        }

        $concrete = $this->bindings[$abstract] ?? $abstract;
        $resolved = is_callable($concrete) && !is_string($concrete)
            ? $concrete($this, $params)
            : $this->build($concrete, $params);

        if (isset($this->singletons[$abstract])) {
            $this->instances[$sKey] = $resolved;
        }

        return $resolved;
    }

    public function get(string $abstract): object { return $this->make($abstract); }
    public function has(string $abstract): bool
    {
        return isset($this->bindings[$abstract])
            || isset($this->instances[$abstract])
            || class_exists($abstract);
    }

    private function build(string $concrete, array $params = []): object
    {
        if (!class_exists($concrete)) {
            throw new \RuntimeException("Cannot resolve [{$concrete}]");
        }

        $ref         = new \ReflectionClass($concrete);
        $constructor = $ref->getConstructor();

        if (!$constructor || $constructor->getNumberOfParameters() === 0) {
            return $ref->newInstance();
        }

        $args = [];
        foreach ($constructor->getParameters() as $param) {
            $name = $param->getName();

            if (array_key_exists($name, $params)) {
                $args[] = $params[$name]; continue;
            }

            $type = $param->getType();
            if ($type && !$type->isBuiltin()) {
                try { $args[] = $this->make($type->getName()); continue; }
                catch (\Throwable) {}
            }

            if ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue(); continue;
            }

            if ($param->isOptional()) { $args[] = null; continue; }

            throw new \RuntimeException("Cannot resolve [{$name}] for [{$concrete}]");
        }

        return $ref->newInstanceArgs($args);
    }

    public function flush(): void
    {
        $this->instances = $this->bindings = $this->singletons = [];
    }
}
