<?php

declare(strict_types=1);

namespace Domain\Environments\Actions;

use Domain\Applications\Commands\ProxyCommand;
use Domain\Applications\DataObjects\ApplicationData;
use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Environments\DataObjects\PodsSleepData;
use Domain\Environments\Models\Environment;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * Whether Pods sleeps on the local host, from the drop-in install.sh --sleep writes next to Pods' own
 * unit. Null on another host, or where Pods isn't installed as the pods application, such as a
 * development setup.
 */
class ReadPodsSleep
{
    public function __construct(
        protected LpodClient $lpod,
    ) {}

    /**
     * @throws LpodException
     */
    public function __invoke(Environment $environment): ?PodsSleepData
    {
        if (! $environment->is_local) {
            return null;
        }

        $installed = array_find(
            $this->lpod->applications($environment),
            fn (ApplicationData $application): bool => $application->name === ProxyCommand::PodsApplication,
        ) !== null;

        if (! $installed) {
            return null;
        }

        $dropIn = array_find(
            $this->lpod->files($environment, ProxyCommand::PodsApplication),
            fn (QuadletFileData $file): bool => $file->name === PodsSleepData::DropIn,
        );

        return PodsSleepData::fromDropIn(
            $dropIn?->content,
            routed: $environment->applicationRoutes()->of(ProxyCommand::PodsApplication)->exists(),
        );
    }
}
