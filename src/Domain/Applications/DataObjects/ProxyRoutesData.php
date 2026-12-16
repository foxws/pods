<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Spatie\LaravelData\Data;

/**
 * The routes lpod kept itself for the proxy, which Pods imports once and removes as it delivers its own.
 */
class ProxyRoutesData extends Data
{
    /**
     * @param  list<RouteData>  $routes
     */
    public function __construct(
        public array $routes,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromLpod(array $payload): self
    {
        return new self(
            routes: array_values(array_map(RouteData::fromLpod(...), $payload['routes'] ?? [])),
        );
    }

    /**
     * @return list<RouteData>
     */
    public function of(string $application): array
    {
        return array_values(array_filter($this->routes, fn (RouteData $route): bool => $route->application === $application));
    }
}
