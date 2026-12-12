<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\Enums\ApplicationTaskKind;
use Domain\Applications\Enums\TaskStep;
use Domain\Applications\Jobs\InstallApplication;
use Domain\Applications\Models\ApplicationTask;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\DataObjects\ManifestData;
use Domain\Quadlets\Support\UnitFile;
use Domain\Users\Models\User;

class QueueApplicationInstall
{
    /**
     * Keeps a record of the install with the steps it takes, and queues it. The secrets must be on
     * the host already: their values never go in the queue.
     *
     * @param  list<array{name: string, content: string}>  $files
     * @param  array{repository: string, reference: string, path: string, commit: ?string, manifest: ?string, manifest_path: ?string}|null  $source
     * @param  list<array{name: string, content: string}>  $dropIns
     * @param  list<array{role: string, host: string, upstream: string, main: bool, via: ?string}>  $routes
     */
    public function __invoke(
        Environment $environment,
        User $user,
        string $application,
        array $files,
        ?ManifestData $manifest = null,
        bool $start = true,
        bool $replace = false,
        ?array $source = null,
        array $dropIns = [],
        array $routes = [],
    ): ApplicationTask {
        $previous = $environment->installations()->firstWhere('application', $application)?->manifest();

        $steps = array_values(array_filter([
            TaskStep::Files,
            UnitFile::dropIns($files) !== [] || $dropIns !== [] ? TaskStep::DropIns : null,
            $start ? TaskStep::Start : null,
            ($manifest->timers ?? []) !== [] || ($previous->timers ?? []) !== [] ? TaskStep::Timers : null,
            $routes !== [] ? TaskStep::Routes : null,
        ]));

        $task = $environment->applicationTasks()->create([
            'user_id' => $user->getKey(),
            'application' => $application,
            'kind' => ApplicationTaskKind::Install,
            'steps' => ApplicationTask::waitingSteps($steps),
        ]);

        InstallApplication::dispatch($task, $files, $start, $replace, $source, $dropIns, $routes);

        return $task;
    }
}
