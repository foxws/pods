<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\Enums\ApplicationTaskKind;
use Domain\Applications\Enums\TaskStep;
use Domain\Applications\Jobs\RemoveApplication;
use Domain\Applications\Models\ApplicationTask;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;

class QueueApplicationRemoval
{
    /**
     * Keeps a record of the removal with the steps it takes, and queues it. The proxy's own routes
     * aren't taken off first, since the proxy goes with them.
     */
    public function __invoke(
        Environment $environment,
        User $user,
        string $application,
        bool $volumes = false,
        bool $images = false,
        bool $secrets = false,
    ): ApplicationTask {
        $unroute = $application !== InstallProxy::Application && $environment->applicationRoutes()->of($application)->exists();

        $task = $environment->applicationTasks()->create([
            'user_id' => $user->getKey(),
            'application' => $application,
            'kind' => ApplicationTaskKind::Remove,
            'steps' => ApplicationTask::waitingSteps(array_values(array_filter([
                $unroute ? TaskStep::Unroute : null,
                TaskStep::Remove,
            ]))),
        ]);

        RemoveApplication::dispatch($task, $volumes, $images, $secrets);

        return $task;
    }
}
