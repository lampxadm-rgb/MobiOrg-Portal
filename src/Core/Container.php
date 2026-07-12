<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Container — Minimal PSR-11-compatible dependency injection container.
 *
 * Supports:
 * - Singleton registrations (shared instances, created once)
 * - Factory closures (new instance each call)
 * - Simple class autowiring (reflected constructor with no params)
 *
 * Usage:
 *   $container = new Container();
 *   $container->set(MyService::class, fn($c) => new MyService());
 *   $svc = $container->get(MyService::class);
 */
class Container
{
    /** @var array<string, callable> */
    private array $factories = [];

    /** @var array<string, mixed> */
    private array $instances = [];

    /** @var array<string, bool> */
    private array $shared = [];

    /**
     * Register a factory closure for a service ID.
     *
     * @param string   $id      Service identifier (typically FQCN)
     * @param callable $factory Factory that returns the instance
     * @param bool     $shared  If true, the instance is created once and cached
     */
    public function set(string $id, callable $factory, bool $shared = true): void
    {
        $this->factories[$id] = $factory;
        $this->shared[$id] = $shared;
        unset($this->instances[$id]);
    }

    /**
     * Register a singleton (shared) factory.
     * Alias of set() with $shared = true.
     *
     * @param string   $id
     * @param callable $factory
     */
    public function singleton(string $id, callable $factory): void
    {
        $this->set($id, $factory, true);
    }

    /**
     * Register an existing instance directly.
     */
    public function instance(string $id, mixed $instance): void
    {
        $this->instances[$id] = $instance;
        $this->shared[$id] = true;
    }

    /**
     * Get a service instance by ID.
     *
     * @throws \RuntimeException if the ID is not found
     */
    public function get(string $id): mixed
    {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }

        if (!isset($this->factories[$id])) {
            if (class_exists($id)) {
                $reflection = new \ReflectionClass($id);
                $constructor = $reflection->getConstructor();
                if ($constructor === null || $constructor->getNumberOfParameters() === 0) {
                    $instance = new $id();
                    if ($this->shared[$id] ?? true) {
                        $this->instances[$id] = $instance;
                    }
                    return $instance;
                }
            }
            throw new \RuntimeException("Service not found: {$id}");
        }

        $instance = ($this->factories[$id])($this);

        if ($this->shared[$id] ?? true) {
            $this->instances[$id] = $instance;
        }

        return $instance;
    }

    /**
     * Check if a service ID is registered.
     */
    public function has(string $id): bool
    {
        return isset($this->factories[$id]) || isset($this->instances[$id]) || class_exists($id);
    }
}