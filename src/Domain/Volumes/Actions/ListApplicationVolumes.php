<?php

declare(strict_types=1);

namespace Domain\Volumes\Actions;

use Domain\Environments\Models\Environment;
use Domain\Volumes\DataObjects\HostVolumeData;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

class ListApplicationVolumes
{
    public function __construct(protected LpodClient $lpod) {}

    /**
     * The volumes the application's containers use, from the host's cached volume list.
     *
     * @return list<HostVolumeData>
     *
     * @throws LpodException
     */
    public function __invoke(Environment $environment, string $application): array
    {
        return array_values(array_filter(
            $this->lpod->volumes($environment),
            fn (HostVolumeData $volume): bool => in_array($application, $volume->applications, true),
        ));
    }

    /**
     * The names of the application's volumes that lpod can export: the ones in Podman's own storage.
     *
     * @return list<string>
     *
     * @throws LpodException
     */
    public function exportable(Environment $environment, string $application): array
    {
        return array_values(array_map(
            fn (HostVolumeData $volume): string => $volume->name,
            array_filter($this($environment, $application), fn (HostVolumeData $volume): bool => $volume->isExportable()),
        ));
    }
}
