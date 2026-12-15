<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Spatie\LaravelData\Data;

/**
 * A unit of an application that sleeps with Sablier, and the names the proxy reaches it by: a
 * container's name, or for a pod, the pod's and those of its containers. A route whose upstream
 * names one of them wakes it.
 */
class SleepingUnitData extends Data
{
    /**
     * @param  list<string>  $names
     * @param  string  $quadlet  the Quadlet that opted in, such as hello.container or hello.pod
     * @param  list<string>  $containers  the container Quadlets it starts and stops, without .container
     * @param  list<string>  $opted_in_by  the files that set [X-Sablier] Enable=true: the Quadlet or its drop-ins
     */
    public function __construct(
        public string $unit,
        public array $names,
        public string $quadlet = '',
        public array $containers = [],
        public array $opted_in_by = [],
    ) {}

    /**
     * Whether a route's target, such as systemd-hello:8000, reaches the unit.
     */
    public function isReachedBy(string $target): bool
    {
        return in_array(strtolower(explode(':', $target, 2)[0]), $this->names, true);
    }

    /**
     * The hostnames whose visits wake the unit: the routes that reach it, or, when none does, the
     * main route and the ones via it, as RenderProxySite sends them through Sablier.
     *
     * @param  list<RouteData>  $routes  with their targets
     * @return list<string>
     */
    public function wokenBy(array $routes): array
    {
        $reaching = array_filter($routes, fn (RouteData $route): bool => $this->isReachedBy((string) $route->target));

        if ($reaching === []) {
            $reaching = array_filter($routes, fn (RouteData $route): bool => $route->main || $route->via === 'main');
        }

        return array_values(array_map(fn (RouteData $route): string => $route->host, $reaching));
    }

    /**
     * Whether a route of its own reaches it, rather than the main route only because none does.
     *
     * @param  list<RouteData>  $routes  with their targets
     */
    public function hasRoute(array $routes): bool
    {
        return array_find($routes, fn (RouteData $route): bool => $this->isReachedBy((string) $route->target)) !== null;
    }
}
