<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Environments\Models\Environment;
use Illuminate\Support\Facades\DB;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * Replaces an application's routes. lpod applies them to the proxy first, and Pods keeps them once it
 * did, so what Pods shows is what the proxy serves. No routes removes them.
 */
class SetApplicationRoutes
{
    public function __construct(
        protected LpodClient $lpod,
        protected ImportRoutes $importRoutes,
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

        $this->lpod->setRoutes($environment, $application, $routes);

        DB::transaction(function () use ($environment, $application, $routes): void {
            $environment->applicationRoutes()->where('application', $application)->delete();

            foreach ($routes as $position => $route) {
                $environment->applicationRoutes()->create([...$route, 'application' => $application, 'position' => $position]);
            }
        });
    }
}
