<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\Enums\ApplicationOperation;
use Domain\Applications\Jobs\DeliverSablierRoutes;
use Domain\Environments\Models\Environment;
use Integrations\Lpod\LpodClient;

class RunApplicationOperation
{
    public function __construct(
        protected LpodClient $lpod,
    ) {}

    /**
     * Queues the operation in systemd without waiting for it to finish. After a start or stop, the routes are
     * given to the proxy again when the application is Sablier (DeliverSablierRoutes, which checks that itself).
     */
    public function __invoke(Environment $environment, string $application, ApplicationOperation $operation): void
    {
        match ($operation) {
            ApplicationOperation::Up => $this->lpod->up($environment, $application),
            ApplicationOperation::Down => $this->lpod->down($environment, $application),
            ApplicationOperation::ForceStop => $this->lpod->forceStop($environment, $application),
            ApplicationOperation::Restart => $this->lpod->restart($environment, $application),
            ApplicationOperation::Redeploy => $this->lpod->redeploy($environment, $application),
        };

        // A restart or redeploy leaves Sablier running before and after, so only a start or stop changes the routes.
        match ($operation) {
            ApplicationOperation::Up => DeliverSablierRoutes::dispatch($environment, $application, started: true),
            ApplicationOperation::Down, ApplicationOperation::ForceStop => DeliverSablierRoutes::dispatch($environment, $application, started: false),
            default => null,
        };
    }
}
