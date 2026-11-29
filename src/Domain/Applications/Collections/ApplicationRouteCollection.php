<?php

declare(strict_types=1);

namespace Domain\Applications\Collections;

use Domain\Applications\DataObjects\RouteData;
use Domain\Applications\Models\ApplicationRoute;
use Illuminate\Database\Eloquent\Collection;

/**
 * Routes, in order: one application's, or a host's.
 *
 * @extends Collection<int, ApplicationRoute>
 */
class ApplicationRouteCollection extends Collection
{
    /**
     * Each application's routes as data, by its name, for a host's routes.
     *
     * @return array<string, list<RouteData>>
     */
    public function toRouteDataByApplication(): array
    {
        /** @var array<string, self> $applications */
        $applications = [];

        foreach ($this->items as $route) {
            $applications[$route->application] ??= new self;
            $applications[$route->application]->push($route);
        }

        return array_map(fn (self $routes): array => $routes->toRouteData(), $applications);
    }

    public function main(): ?ApplicationRoute
    {
        return $this->first(fn (ApplicationRoute $route): bool => $route->main);
    }

    /**
     * Each goes to its upstream, and one via the main route to the main route's: on-demand's socket,
     * which lpod's own targets could name, is gone.
     *
     * @return list<RouteData>
     */
    public function toRouteData(): array
    {
        $main = $this->main();

        return array_values($this->map(fn (ApplicationRoute $route): RouteData => new RouteData(
            application: $route->application,
            role: $route->role,
            host: $route->host,
            upstream: $route->upstream,
            main: $route->main,
            via: $route->via,
            target: $route->via === 'main' && $main !== null ? $main->upstream : $route->upstream,
        ))->all());
    }
}
