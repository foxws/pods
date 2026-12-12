<?php

declare(strict_types=1);

use Domain\Applications\Enums\InstallStep;
use Domain\Applications\Models\ApplicationInstall;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
use Modules\Web\Applications\Controllers\ApplicationInstallController;

beforeEach(function () {
    $this->owner = User::factory()->create()->assignRole('super-admin');
    $this->environment = Environment::factory()->create();
});

it('gives how far an install got, without asking the host', function () {
    $lpod = fakeLpod();
    $install = ApplicationInstall::factory()->for($this->environment)->create([
        'steps' => ApplicationInstall::waitingSteps([InstallStep::Files, InstallStep::Start]),
    ]);
    $install->advanceTo(InstallStep::Files);
    $install->advanceTo(InstallStep::Start);

    $this->actingAs($this->owner)
        ->getJson(action([ApplicationInstallController::class, 'show'], [$this->environment, $install]))
        ->assertOk()
        ->assertJson([
            'id' => $install->ulid,
            'application' => 'uptime-kuma',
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
    $install = ApplicationInstall::factory()->create();

    $this->actingAs($this->owner)
        ->getJson(action([ApplicationInstallController::class, 'show'], [$this->environment, $install]))
        ->assertNotFound();
});

it('forbids users who are not the owner', function () {
    $install = ApplicationInstall::factory()->for($this->environment)->create();

    $this->actingAs(User::factory()->create())
        ->getJson(action([ApplicationInstallController::class, 'show'], [$this->environment, $install]))
        ->assertForbidden();
});
