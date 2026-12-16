<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ApplicationSleepData;
use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Applications\DataObjects\SleepingUnitData;
use Domain\Applications\DataObjects\SleepUnitData;
use Domain\Containers\DataObjects\HostContainerData;
use Domain\Environments\Models\Environment;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * How an application sleeps with Sablier, for its pages: each unit that opted in, whether it runs, and
 * the routes Pods keeps that wake it, from the cached container list and the database.
 */
class DescribeSleep
{
    public function __construct(
        protected LpodClient $lpod,
        protected ResolveSleepingUnits $resolveSleepingUnits,
        protected FindSablier $findSablier,
    ) {}

    /**
     * @param  list<QuadletFileData|array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>  $files  the application's, as lpod reads them on the host
     *
     * @throws LpodException
     */
    public function __invoke(Environment $environment, string $application, array $files): ApplicationSleepData
    {
        $sleepers = $this->resolveSleepingUnits->sleepers($environment, $application, $files);

        $routes = $environment->applicationRoutes()->of($application)->ordered()->get()->toRouteData();

        $running = array_values(array_map(
            fn (HostContainerData $container): string => substr((string) $container->quadlet, 0, -strlen('.container')),
            array_filter(
                $this->lpod->containers($environment),
                fn (HostContainerData $container): bool => $container->application === $application && $container->state === 'running' && str_ends_with((string) $container->quadlet, '.container'),
            ),
        ));

        return new ApplicationSleepData(
            units: array_map(fn (SleepingUnitData $sleeper): SleepUnitData => SleepUnitData::fromSleeper($sleeper, $routes, $running), $sleepers),
            sablier: $this->findSablier->container($environment) !== null,
        );
    }
}
