<?php

declare(strict_types=1);

namespace Domain\Applications\Jobs;

use Domain\Applications\Actions\DeliverRoutes;
use Domain\Applications\Enums\TaskStep;
use Domain\Applications\Models\ApplicationTask;
use Domain\Applications\Notifications\ApplicationTaskFinished;
use Domain\Users\Enums\PinType;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;
use Throwable;

/**
 * Removes an application from its host, which stops its units and can delete its volumes, images
 * and secrets, and tells the user who asked how it went.
 */
class RemoveApplication implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * lpod's own timeouts come first: the remove's 300 seconds, and the routes'.
     */
    public int $timeout = 600;

    public bool $failOnTimeout = true;

    public function __construct(
        public ApplicationTask $task,
        public bool $volumes = false,
        public bool $images = false,
        public bool $secrets = false,
    ) {}

    public function handle(LpodClient $lpod, DeliverRoutes $deliverRoutes): void
    {
        $task = $this->task;
        $environment = $task->environment;
        $application = $task->application;

        // The routes come off the proxy first: a proxy drop-in that names the application's network,
        // which goes with it, would keep the proxy from starting.
        if ($this->takes(TaskStep::Unroute)) {
            $task->advanceTo(TaskStep::Unroute);

            try {
                $deliverRoutes($environment, [$application => []]);
            } catch (LpodException $exception) {
                $task->warn(__('Remove pods-proxy.container.d/:file on the proxy\'s page if it doesn\'t start. :error', [
                    'file' => basename(DeliverRoutes::networksDropIn($application)),
                    'error' => $exception->getMessage(),
                ]));
            }
        }

        $task->advanceTo(TaskStep::Remove);

        try {
            // Other applications' routes can join its network too, such as Sablier's, which they go through.
            if ($deliverRoutes->joinsNetworksOf($environment, $application)) {
                $deliverRoutes($environment, $environment->applicationRoutes()->notOf($application)->ordered()->get()->toRouteDataByApplication(), withoutSablierOf: $application);
            }

            $lpod->removeApplication($environment, $application, volumes: $this->volumes, images: $this->images, secrets: $this->secrets);
        } catch (LpodException $exception) {
            // A removal lpod refused is an outcome to show, not a job to retry.
            $this->failed($exception);

            return;
        }

        $environment->installations()->where('application', $application)->delete();
        $environment->pins()->ofType(PinType::Application)->where('name', $application)->delete();
        $environment->applicationRoutes()->of($application)->delete();

        $task->complete();

        $this->notify();
    }

    /**
     * Also runs when the job times out or the worker gives up on it, so a removal never stays running.
     */
    public function failed(?Throwable $exception): void
    {
        $this->task->fail($exception?->getMessage() ?: __('The removal stopped before it finished.'));

        $this->notify();
    }

    protected function takes(TaskStep $step): bool
    {
        return collect($this->task->steps)->contains('step', $step->value);
    }

    protected function notify(): void
    {
        // Reverb may be asleep; the overlay that polls the task shows the outcome anyway.
        rescue(fn () => $this->task->user?->notify(new ApplicationTaskFinished($this->task)), report: false);
    }
}
