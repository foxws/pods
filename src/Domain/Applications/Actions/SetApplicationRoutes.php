<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\Collections\ApplicationRouteCollection;
use Domain\Applications\Models\ApplicationRoute;
use Domain\Environments\Models\Environment;
use Illuminate\Support\Facades\DB;
use Integrations\Lpod\Exceptions\LpodException;

/**
 * Replaces an application's routes. The proxy gets them first, and Pods keeps them once it did, so what
 * Pods shows is what the proxy serves. Without a proxy on the host, Pods only keeps them, and installing
 * the proxy delivers them. No routes removes them.
 */
class SetApplicationRoutes
{
    public function __construct(
        protected ImportRoutes $importRoutes,
        protected DeliverRoutes $deliverRoutes,
    ) {}

    /**
     * @param  list<array{role: string, host: string, upstream: string, main: bool, via: ?string}>  $routes  from RouteData::forLpod()
     *
     * @throws LpodException
     */
    public function __invoke(Environment $environment, string $application, array $routes): void
    {
        // So the host's other routes are kept before this application's are, and a later import can't bring back old ones.
        $this->importRoutes->once($environment);

        $models = new ApplicationRouteCollection(array_map(
            fn (array $route, int $position): ApplicationRoute => new ApplicationRoute([...$route, 'application' => $application, 'position' => $position]),
            $routes,
            array_keys($routes),
        ));

        ($this->deliverRoutes)($environment, [$application => $models->toRouteData()]);

        DB::transaction(function () use ($environment, $application, $models): void {
            $environment->applicationRoutes()->of($application)->delete();
            $environment->applicationRoutes()->saveMany($models);
        });
    }
}
