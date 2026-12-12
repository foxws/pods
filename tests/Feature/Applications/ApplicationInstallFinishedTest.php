<?php

declare(strict_types=1);

use Domain\Applications\Enums\ApplicationInstallStatus;
use Domain\Applications\Enums\InstallStep;
use Domain\Applications\Models\ApplicationInstall;
use Domain\Applications\Notifications\ApplicationInstallFinished;

it('is stored before it is broadcast', function () {
    $install = ApplicationInstall::factory()->create();

    expect((new ApplicationInstallFinished($install))->via($install->user))->toBe(['database', 'broadcast']);
});

it('stores an installed application with a link to its page', function () {
    $install = ApplicationInstall::factory()->create(['status' => ApplicationInstallStatus::Completed]);

    expect((new ApplicationInstallFinished($install))->toDatabase($install->user))->toBe([
        'title' => 'uptime-kuma is installed',
        'message' => "Pods installed it on {$install->environment->name}.",
        'level' => 'success',
        'url' => route('environments.applications.show', [$install->environment, 'uptime-kuma'], absolute: false),
        'environment' => $install->environment->name,
    ]);
});

it('stores which steps did not work as a warning', function () {
    $install = ApplicationInstall::factory()->create([
        'steps' => ApplicationInstall::waitingSteps([InstallStep::Files, InstallStep::Routes]),
    ]);
    $install->advanceTo(InstallStep::Routes);
    $install->warn('Caddy didn\'t reload.');
    $install->complete();

    expect((new ApplicationInstallFinished($install))->toDatabase($install->user))->toMatchArray([
        'title' => 'uptime-kuma is installed, but not all of it is set up',
        'message' => 'Route the hostnames didn\'t work: Caddy didn\'t reload.',
        'level' => 'warning',
    ]);
});

it('stores why an install failed, with a link to the applications of its host', function () {
    $install = ApplicationInstall::factory()->failed('The files are invalid.')->create();

    expect((new ApplicationInstallFinished($install))->toDatabase($install->user))->toMatchArray([
        'title' => 'uptime-kuma wasn\'t installed',
        'message' => 'The files are invalid.',
        'level' => 'error',
        'url' => route('environments.applications.index', $install->environment, absolute: false),
    ]);
});
