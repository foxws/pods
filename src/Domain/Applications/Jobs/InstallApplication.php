<?php

declare(strict_types=1);

namespace Domain\Applications\Jobs;

use Domain\Applications\Actions\ApplyManifestTimers;
use Domain\Applications\Actions\SetApplicationRoutes;
use Domain\Applications\Enums\TaskStep;
use Domain\Applications\Models\ApplicationTask;
use Domain\Applications\Notifications\ApplicationTaskFinished;
use Domain\Quadlets\Actions\InstallQuadlets;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Integrations\Lpod\Exceptions\LpodException;
use Throwable;

/**
 * Installs an application's files on its host, starts it, and sets up its timers and routes, one
 * step after another, so the page that queued it can show how far it got. The secrets were created
 * before it was queued, since their values never go in the queue. The files can hold an .env file
 * a unit reads, so the job is encrypted.
 */
class InstallApplication implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * lpod's own timeouts come first: the install's 600 seconds, the timers' and the routes'.
     */
    public int $timeout = 1200;

    public bool $failOnTimeout = true;

    /**
     * @param  list<array{name: string, content: string}>  $files
     * @param  array{repository: string, reference: string, path: string, commit: ?string, manifest: ?string, manifest_path: ?string}|null  $source
     * @param  list<array{name: string, content: string}>  $dropIns
     * @param  list<array{role: string, host: string, upstream: string, main: bool, via: ?string}>  $routes
     */
    public function __construct(
        public ApplicationTask $task,
        public array $files,
        public bool $start = true,
        public bool $replace = false,
        public ?array $source = null,
        public array $dropIns = [],
        public array $routes = [],
    ) {}

    public function handle(InstallQuadlets $installQuadlets, ApplyManifestTimers $applyManifestTimers, SetApplicationRoutes $setApplicationRoutes): void
    {
        $task = $this->task;
        $environment = $task->environment;
        $application = $task->application;

        $previousManifest = $environment->installations()->firstWhere('application', $application)?->manifest();

        try {
            $installQuadlets(
                environment: $environment,
                application: $application,
                files: $this->files,
                start: $this->start,
                replace: $this->replace,
                source: $this->source,
                dropIns: $this->dropIns,
                progress: fn (TaskStep $step) => $task->advanceTo($step),
            );
        } catch (LpodException $exception) {
            // An install lpod refused is an outcome to show, not a job to retry.
            $this->failed($exception);

            return;
        }

        if ($this->takes(TaskStep::Timers)) {
            $task->advanceTo(TaskStep::Timers);

            try {
                $applyManifestTimers($environment, $application, $environment->installations()->firstWhere('application', $application)?->manifest(), $previousManifest);
            } catch (LpodException $exception) {
                $task->warn($exception->getMessage());
            }
        }

        if ($this->routes !== []) {
            $task->advanceTo(TaskStep::Routes);

            try {
                $setApplicationRoutes($environment, $application, $this->routes);
            } catch (LpodException $exception) {
                $task->warn($exception->getMessage());
            }
        }

        if ($this->start) {
            DeliverSablierRoutes::dispatch($environment, $application, started: true);
        }

        $task->complete();

        $this->notify();
    }

    /**
     * Also runs when the job times out or the worker gives up on it, so an install never stays running.
     */
    public function failed(?Throwable $exception): void
    {
        $this->task->fail($exception?->getMessage() ?: __('The install stopped before it finished.'));

        $this->notify();
    }

    protected function takes(TaskStep $step): bool
    {
        return collect($this->task->steps)->contains('step', $step->value);
    }

    protected function notify(): void
    {
        // Reverb may be asleep; the overlay that polls the install shows the outcome anyway.
        rescue(fn () => $this->task->user?->notify(new ApplicationTaskFinished($this->task)), report: false);
    }
}
