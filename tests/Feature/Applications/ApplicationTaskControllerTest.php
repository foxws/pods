<?php

declare(strict_types=1);

use Domain\Applications\Enums\TaskStep;
use Domain\Applications\Models\ApplicationTask;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
use Modules\Web\Applications\Controllers\ApplicationTaskController;

beforeEach(function () {
    $this->owner = User::factory()->create()->assignRole('super-admin');
    $this->environment = Environment::factory()->create();
});

it('gives how far an install got, without asking the host', function () {
    $lpod = fakeLpod();
    $task = ApplicationTask::factory()->for($this->environment)->create([
        'steps' => ApplicationTask::waitingSteps([TaskStep::Files, TaskStep::Start]),
    ]);
    $task->advanceTo(TaskStep::Files);
    $task->advanceTo(TaskStep::Start);

    $this->actingAs($this->owner)
        ->getJson(action([ApplicationTaskController::class, 'show'], [$this->environment, $task]))
        ->assertOk()
        ->assertJson([
            'id' => $task->ulid,
            'application' => 'uptime-kuma',
            'kind' => 'install',
            'title' => 'Installing uptime-kuma',
            'summary' => null,
            'status' => 'running',
            'steps' => [
                ['step' => 'files', 'label' => 'Install the Quadlet files', 'status' => 'done', 'message' => null],
                ['step' => 'start', 'label' => 'Start the units', 'status' => 'running', 'message' => null],
            ],
            'error' => null,
        ]);

    $lpod->assertNothingRan();
});

it('only gives an install of its own host', function () {
    $task = ApplicationTask::factory()->create();

    $this->actingAs($this->owner)
        ->getJson(action([ApplicationTaskController::class, 'show'], [$this->environment, $task]))
        ->assertNotFound();
});

it('forbids users who are not the owner', function () {
    $task = ApplicationTask::factory()->for($this->environment)->create();

    $this->actingAs(User::factory()->create())
        ->getJson(action([ApplicationTaskController::class, 'show'], [$this->environment, $task]))
        ->assertForbidden();
});
