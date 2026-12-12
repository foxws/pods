<?php

declare(strict_types=1);

use Domain\Applications\Enums\ApplicationTaskStatus;
use Domain\Applications\Enums\TaskStep;
use Domain\Applications\Models\ApplicationTask;
use Domain\Applications\Notifications\ApplicationTaskFinished;

it('is stored before it is broadcast', function () {
    $task = ApplicationTask::factory()->create();

    expect((new ApplicationTaskFinished($task))->via($task->user))->toBe(['database', 'broadcast']);
});

it('stores an installed application with a link to its page', function () {
    $task = ApplicationTask::factory()->create(['status' => ApplicationTaskStatus::Completed]);

    expect((new ApplicationTaskFinished($task))->toDatabase($task->user))->toBe([
        'title' => 'uptime-kuma is installed',
        'message' => "Pods installed it on {$task->environment->name}.",
        'level' => 'success',
        'url' => route('environments.applications.show', [$task->environment, 'uptime-kuma'], absolute: false),
        'environment' => $task->environment->name,
    ]);
});

it('stores which steps did not work as a warning', function () {
    $task = ApplicationTask::factory()->create([
        'steps' => ApplicationTask::waitingSteps([TaskStep::Files, TaskStep::Routes]),
    ]);
    $task->advanceTo(TaskStep::Routes);
    $task->warn('Caddy didn\'t reload.');
    $task->complete();

    expect((new ApplicationTaskFinished($task))->toDatabase($task->user))->toMatchArray([
        'title' => 'uptime-kuma is installed, but not all of it is set up',
        'message' => 'Route the hostnames didn\'t work: Caddy didn\'t reload.',
        'level' => 'warning',
    ]);
});

it('stores why an install failed, with a link to the applications of its host', function () {
    $task = ApplicationTask::factory()->failed('The files are invalid.')->create();

    expect((new ApplicationTaskFinished($task))->toDatabase($task->user))->toMatchArray([
        'title' => 'uptime-kuma wasn\'t installed',
        'message' => 'The files are invalid.',
        'level' => 'error',
        'url' => route('environments.applications.index', $task->environment, absolute: false),
    ]);
});

it('stores a removed application with a link to the applications of its host', function () {
    $task = ApplicationTask::factory()->removal()->create(['application' => 'immich', 'status' => ApplicationTaskStatus::Completed]);

    expect((new ApplicationTaskFinished($task))->toDatabase($task->user))->toBe([
        'title' => 'immich is removed',
        'message' => "Pods removed it from {$task->environment->name}.",
        'level' => 'success',
        'url' => route('environments.applications.index', $task->environment, absolute: false),
        'environment' => $task->environment->name,
    ]);
});

it('stores why a removal failed', function () {
    $task = ApplicationTask::factory()->removal()->failed('Unit immich-pod.service is busy')->create(['application' => 'immich']);

    expect((new ApplicationTaskFinished($task))->toDatabase($task->user))->toMatchArray([
        'title' => 'immich wasn\'t removed',
        'message' => 'Unit immich-pod.service is busy',
        'level' => 'error',
    ]);
});
