<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ApplicationData;
use Domain\Applications\Enums\UnitStatus;
use Domain\Environments\Models\Environment;

/**
 * Shows the stopped applications whose routes Pods last sent through Sablier as sleeping, in lists that
 * can't read every application's files: what DeliverRoutes remembered, rather than the host's files now,
 * which the application's own page reads.
 */
class MarkSleepingApplications
{
    /**
     * @param  list<ApplicationData>  $applications
     * @return list<ApplicationData>
     */
    public function __invoke(Environment $environment, array $applications): array
    {
        $sleeping = $environment->sleeping_applications ?? [];

        if ($sleeping === []) {
            return $applications;
        }

        foreach ($applications as $application) {
            if ($application->status === UnitStatus::Stopped && in_array($application->name, $sleeping, true)) {
                $application->status = UnitStatus::Sleeping;
            }
        }

        return $applications;
    }
}
