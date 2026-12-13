<?php

declare(strict_types=1);

namespace Domain\Applications\Jobs;

use Domain\Applications\Actions\DeliverRoutes;
use Domain\Applications\Actions\FindSablier;
use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Applications\Enums\UnitStatus;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\Support\UnitFile;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Sleep;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * Gives the proxy every route of the host again once Pods started, stopped or installed Sablier, so the
 * routes of applications that sleep with it go through it while it runs, and straight to them while it
 * doesn't. Pods queues the start or stop without waiting for systemd, so this waits for the unit to get
 * where it was sent first. For any other application it does nothing.
 */
class DeliverSablierRoutes implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * Longer than the wait for the unit, plus the routes.
     */
    public int $timeout = 420;

    public bool $failOnTimeout = true;

    /**
     * How long it waits for the unit to start or stop, in seconds.
     */
    public const int Wait = 180;

    /**
     * @param  bool  $started  whether Pods started the application, or else stopped it
     */
    public function __construct(
        public Environment $environment,
        public string $application,
        public bool $started,
    ) {}

    /**
     * @throws LpodException
     */
    public function handle(LpodClient $lpod, DeliverRoutes $deliverRoutes): void
    {
        if (! $this->environment->applicationRoutes()->exists() || ! $this->runsSablier($lpod)) {
            return;
        }

        $deadline = now()->addSeconds(self::Wait);

        while (! $this->settled($lpod) && now()->lt($deadline)) {
            Sleep::for(3)->seconds();
        }

        $deliverRoutes->all($this->environment);
    }

    /**
     * Whether one of the application's containers runs the Sablier image, from its Quadlets, since a
     * stopped one has no container to tell.
     *
     * @throws LpodException
     */
    protected function runsSablier(LpodClient $lpod): bool
    {
        $files = array_map(
            fn (QuadletFileData $file): array => ['name' => $file->name, 'content' => $file->content],
            $lpod->files($this->environment, $this->application),
        );

        return array_any(
            $files,
            fn (array $file): bool => ! str_contains($file['name'], '/') && str_ends_with($file['name'], '.container')
                && preg_match(FindSablier::ImagePattern, (string) UnitFile::effectiveValue($files, $file['name'], 'Container', 'Image')) === 1,
        );
    }

    /**
     * Whether the application got where Pods sent it: running (or failed) after a start, and no longer
     * active after a stop.
     *
     * @throws LpodException
     */
    protected function settled(LpodClient $lpod): bool
    {
        $lpod->unitsChanged($this->environment, $this->application);

        $status = $lpod->application($this->environment, $this->application)->application->status;

        return $this->started
            ? in_array($status, [UnitStatus::Running, UnitStatus::Failed], true)
            : ! $status->isActive() && ! $status->isTransitioning();
    }
}
