<?php

declare(strict_types=1);

namespace App\Core;

final class Router
{
    /** @var array<string, array<string, callable>> */
    private array $routes = [];

    public function get(string $path, callable $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    public function post(string $path, callable $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    private function add(string $method, string $path, callable $handler): void
    {
        $normalizedPath = '/' . trim($path, '/');
        $this->routes[$method][$normalizedPath] = $handler;
    }

    public function dispatch(string $method, string $path): void
    {
        $normalizedPath = '/' . trim($path, '/');
        $handler = $this->routes[strtoupper($method)][$normalizedPath] ?? null;

        if ($handler === null) {
            Response::error('NOT_FOUND', 'Endpoint not found', 404);
            return;
        }

        $handler();
    }
}
