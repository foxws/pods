<?php

declare(strict_types=1);

use Domain\Applications\Enums\ApplicationInstallStatus;
use Domain\Applications\Enums\InstallStep;
use Domain\Applications\Jobs\InstallApplication;
use Domain\Applications\Models\ApplicationInstall;
use Domain\Applications\Notifications\ApplicationInstallFinished;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Integrations\Ssh\HostResult;

beforeEach(function () {
    $this->files = [
        ['name' => 'uptime-kuma.container', 'content' => "[Container]\nImage=docker.io/louislam/uptime-kuma:2\n"],
        ['name' => 'uptime-kuma-data.volume', 'content' => "[Volume]\n"],
    ];
});

/**
 * @param  list<InstallStep>  $steps
 */
function queuedInstall(array $steps): ApplicationInstall
{
    return ApplicationInstall::factory()->create(['steps' => ApplicationInstall::waitingSteps($steps)]);
}

/**
 * @return array<string, string>
 */
function stepStatuses(ApplicationInstall $install): array
{
    return array_column($install->refresh()->steps, 'status', 'step');
}

it('installs the files, starts the application and tells the user', function () {
    $lpod = fakeLpod();
    $install = queuedInstall([InstallStep::Files, InstallStep::Start]);

    app()->call([new InstallApplication($install, $this->files), 'handle']);

    expect($install->refresh())
        ->status->toBe(ApplicationInstallStatus::Completed)
        ->started_at->not->toBeNull()
        ->finished_at->not->toBeNull()
        ->and(stepStatuses($install))->toBe(['files' => 'done', 'start' => 'done'])
        ->and($install->environment->installations()->sole()->application)->toBe('uptime-kuma');

    $lpod->assertRan(fn (array $arguments, ?string $input) => $arguments === ['quadlet', 'install', 'uptime-kuma', '--start', '--stdin', '--json']
        && json_decode($input, true) === ['files' => $this->files]);
    Notification::assertSentTo($install->user, ApplicationInstallFinished::class, fn (ApplicationInstallFinished $notification): bool => $notification->install->is($install));
});

it('writes the drop-ins before the units first start', function () {
    $lpod = fakeLpod();
    $install = queuedInstall([InstallStep::Files, InstallStep::DropIns, InstallStep::Start]);
    $dropIn = ['name' => 'uptime-kuma-data.volume.d/folder.local.conf', 'content' => "[Volume]\nDevice=%h/kuma\n"];

    app()->call([new InstallApplication($install, $this->files, dropIns: [$dropIn]), 'handle']);

    expect(stepStatuses($install))->toBe(['files' => 'done', 'drop-ins' => 'done', 'start' => 'done']);

    $calls = collect($lpod->recorded())->map(fn (array $call): string => implode(' ', $call['arguments']));

    expect($calls->filter(fn (string $call): bool => str_contains($call, 'install') || str_contains($call, 'files write') || str_contains($call, ' up '))->values()->all())->toBe([
        'quadlet install uptime-kuma --stdin --json',
        'uptime-kuma files write uptime-kuma-data.volume.d/folder.local.conf --stdin --json',
        'uptime-kuma up --no-block --json',
    ]);
});

it('keeps lpod\'s error on the step that failed, and does not go on', function () {
    $lpod = fakeLpod()->respond('quadlet install *', new HostResult(1, '', 'uptime-kuma.container: unsupported key Imagee'));
    $install = queuedInstall([InstallStep::Files, InstallStep::Start, InstallStep::Routes]);

    app()->call([new InstallApplication($install, $this->files, routes: [['role' => 'app', 'host' => 'kuma.home.arpa', 'upstream' => 'systemd-uptime-kuma:3001', 'main' => true, 'via' => null]]), 'handle']);

    $install->refresh();

    expect($install)
        ->status->toBe(ApplicationInstallStatus::Failed)
        ->error->toContain('unsupported key Imagee')
        ->and($install->steps[0])->toMatchArray(['step' => 'files', 'status' => 'failed'])
        ->and($install->steps[0]['message'])->toContain('unsupported key Imagee')
        ->and(stepStatuses($install))->toMatchArray(['start' => 'pending', 'routes' => 'pending'])
        ->and($install->environment->installations()->exists())->toBeFalse()
        ->and($install->environment->applicationRoutes()->of('uptime-kuma')->exists())->toBeFalse();

    expect(collect($lpod->recorded())->pluck('arguments')->filter(fn (array $arguments): bool => in_array('exec', $arguments, true)))->toBeEmpty();
    Notification::assertSentTo($install->user, ApplicationInstallFinished::class);
});

it('still counts the install when its timers could not be set up', function () {
    fakeLpod()->respond('nextcloud timers set *', new HostResult(1, '', 'nextcloud-cron.container is not one of nextcloud\'s containers'));
    $install = ApplicationInstall::factory()->create([
        'application' => 'nextcloud',
        'steps' => ApplicationInstall::waitingSteps([InstallStep::Files, InstallStep::Start, InstallStep::Timers]),
    ]);
    $manifest = "version: 1\nname: nextcloud\ntimers:\n  cron:\n    container: nextcloud-cron\n    on_calendar: hourly\n";

    app()->call([new InstallApplication($install, $this->files, source: [
        'repository' => 'https://github.com/foxws/quadlets', 'reference' => 'main', 'path' => 'nextcloud', 'commit' => 'a41f9c2', 'manifest' => $manifest, 'manifest_path' => '',
    ]), 'handle']);

    $install->refresh();

    expect($install->status)->toBe(ApplicationInstallStatus::Completed)
        ->and(stepStatuses($install))->toBe(['files' => 'done', 'start' => 'done', 'timers' => 'warning'])
        ->and($install->steps[2]['message'])->toContain('is not one of nextcloud\'s containers')
        ->and($install->hasWarnings())->toBeTrue();
});

it('routes the hostnames once the application is installed', function () {
    $lpod = fakeLpod();
    $install = queuedInstall([InstallStep::Files, InstallStep::Start, InstallStep::Routes]);

    app()->call([new InstallApplication($install, $this->files, routes: [['role' => 'app', 'host' => 'kuma.home.arpa', 'upstream' => 'systemd-uptime-kuma:3001', 'main' => true, 'via' => null]]), 'handle']);

    expect(stepStatuses($install))->toBe(['files' => 'done', 'start' => 'done', 'routes' => 'done'])
        ->and($install->environment->applicationRoutes()->of('uptime-kuma')->sole())
        ->application->toBe('uptime-kuma')
        ->host->toBe('kuma.home.arpa');

    expect(collect($lpod->recorded())->pluck('arguments')->search(['quadlet', 'install', 'uptime-kuma', '--start', '--stdin', '--json']))
        ->toBeLessThan(collect($lpod->recorded())->pluck('arguments')->search(fn (array $arguments): bool => in_array('exec', $arguments, true)));
});

it('fails an install the worker gave up on', function () {
    $install = queuedInstall([InstallStep::Files, InstallStep::Start]);
    $install->advanceTo(InstallStep::Files);

    (new InstallApplication($install, $this->files))->failed(null);

    expect($install->refresh())
        ->status->toBe(ApplicationInstallStatus::Failed)
        ->error->toBe('The install stopped before it finished.')
        ->and(stepStatuses($install))->toBe(['files' => 'failed', 'start' => 'pending']);

    Notification::assertSentTo($install->user, ApplicationInstallFinished::class);
});

it('keeps the files out of the queue in plain text', function () {
    $install = queuedInstall([InstallStep::Files]);
    $files = [['name' => 'shop.env', 'content' => 'STRIPE_SECRET=sk_live_hunter2']];

    // The suite fakes the queue, so push onto the real database queue.
    app()->forgetInstance('queue');
    app('queue')->connection('database')->push(new InstallApplication($install, $files));

    expect(DB::table('jobs')->sole()->payload)->not->toContain('sk_live_hunter2');
});
