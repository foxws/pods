<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ApplicationData;
use Domain\Applications\Enums\UnitStatus;
use Domain\Containers\DataObjects\HostContainerData;
use Domain\Environments\Models\Environment;
use Domain\Pods\DataObjects\PodData;

/**
 * Shows what Pods last sent through Sablier as sleeping while it's stopped, in lists that can't read every
 * application's files: what DeliverRoutes remembered, rather than the host's files now, which an
 * application's own page reads. Applications, and the rows of the Containers and Pods lists that are a
 * Quadlet's unit without a container or pod (lpod's --units), since Podman removes those when they stop.
 */
class MarkSleepingApplications
{
    /**
     * The state lpod gives a Quadlet's unit that isn't running, and the one Pods shows instead while it sleeps.
     */
    public const string Inactive = 'inactive';

    public const string Sleeping = 'sleeping';

    /**
     * @param  list<ApplicationData>  $applications
     * @return list<ApplicationData>
     */
    public function __invoke(Environment $environment, array $applications): array
    {
        $sleeping = $environment->sleeping_applications ?? [];

        foreach ($applications as $application) {
            if ($application->status === UnitStatus::Stopped && array_key_exists($application->name, $sleeping)) {
                $application->status = UnitStatus::Sleeping;
            }
        }

        return $applications;
    }

    /**
     * @param  list<HostContainerData>  $containers
     * @return list<HostContainerData>
     */
    public function containers(Environment $environment, array $containers): array
    {
        foreach ($containers as $container) {
            if ($container->id === null && $container->state === self::Inactive && $this->sleeps($environment, $container->application, $container->quadlet)) {
                $container->state = self::Sleeping;
            }
        }

        return $containers;
    }

    /**
     * @param  list<PodData>  $pods
     * @return list<PodData>
     */
    public function pods(Environment $environment, array $pods): array
    {
        foreach ($pods as $pod) {
            if ($pod->id === null && $pod->status === self::Inactive && $this->sleeps($environment, $pod->application, $pod->quadlet)) {
                $pod->status = self::Sleeping;
            }
        }

        return $pods;
    }

    /**
     * Whether a Quadlet of an application sleeps, as Pods last delivered its routes.
     */
    protected function sleeps(Environment $environment, ?string $application, ?string $quadlet): bool
    {
        if ($application === null || $quadlet === null) {
            return false;
        }

        return in_array($quadlet, $environment->sleeping_applications[$application] ?? [], true);
    }
}
