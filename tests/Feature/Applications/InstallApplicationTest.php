<?php

declare(strict_types=1);

use Domain\Applications\Enums\ApplicationTaskStatus;
use Domain\Applications\Enums\TaskStep;
use Domain\Applications\Jobs\InstallApplication;
use Domain\Applications\Models\ApplicationTask;
use Domain\Applications\Notifications\ApplicationTaskFinished;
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
 * @param  list<TaskStep>  $steps
 */
function queuedTask(array $steps): ApplicationTask
{
    return ApplicationTask::factory()->create(['steps' => ApplicationTask::waitingSteps($steps)]);
}

/**
 * @return array<string, string>
 */
function stepStatuses(ApplicationTask $task): array
{
    return array_column($task->refresh()->steps, 'status', 'step');
}

it('installs the files, starts the application and tells the user', function () {
    $lpod = fakeLpod();
    $task = queuedTask([TaskStep::Files, TaskStep::Start]);

    app()->call([new InstallApplication($task, $this->files), 'handle']);

    expect($task->refresh())
        ->status->toBe(ApplicationTaskStatus::Completed)
        ->started_at->not->toBeNull()
        ->finished_at->not->toBeNull()
        ->and(stepStatuses($task))->toBe(['files' => 'done', 'start' => 'done'])
        ->and($task->environment->installations()->sole()->application)->toBe('uptime-kuma');

    $lpod->assertRan(fn (array $arguments, ?string $input) => $arguments === ['quadlet', 'install', 'uptime-kuma', '--start', '--stdin', '--json']
        && json_decode($input, true) === ['files' => $this->files]);
    Notification::assertSentTo($task->user, ApplicationTaskFinished::class, fn (ApplicationTaskFinished $notification): bool => $notification->task->is($task));
});

it('writes the drop-ins before the units first start', function () {
    $lpod = fakeLpod();
    $task = queuedTask([TaskStep::Files, TaskStep::DropIns, TaskStep::Start]);
    $dropIn = ['name' => 'uptime-kuma-data.volume.d/folder.local.conf', 'content' => "[Volume]\nDevice=%h/kuma\n"];

    app()->call([new InstallApplication($task, $this->files, dropIns: [$dropIn]), 'handle']);

    expect(stepStatuses($task))->toBe(['files' => 'done', 'drop-ins' => 'done', 'start' => 'done']);

    $calls = collect($lpod->recorded())->map(fn (array $call): string => implode(' ', $call['arguments']));

    expect($calls->filter(fn (string $call): bool => str_contains($call, 'install') || str_contains($call, 'files write') || str_contains($call, ' up '))->values()->all())->toBe([
        'quadlet install uptime-kuma --stdin --json',
        'uptime-kuma files write uptime-kuma-data.volume.d/folder.local.conf --stdin --json',
        'uptime-kuma up --no-block --json',
    ]);
});

it('keeps lpod\'s error on the step that failed, and does not go on', function () {
    $lpod = fakeLpod()->respond('quadlet install *', new HostResult(1, '', 'uptime-kuma.container: unsupported key Imagee'));
    $task = queuedTask([TaskStep::Files, TaskStep::Start, TaskStep::Routes]);

    app()->call([new InstallApplication($task, $this->files, routes: [['role' => 'app', 'host' => 'kuma.home.arpa', 'upstream' => 'systemd-uptime-kuma:3001', 'main' => true, 'via' => null]]), 'handle']);

    $task->refresh();

    expect($task)
        ->status->toBe(ApplicationTaskStatus::Failed)
        ->error->toContain('unsupported key Imagee')
        ->and($task->steps[0])->toMatchArray(['step' => 'files', 'status' => 'failed'])
        ->and($task->steps[0]['message'])->toContain('unsupported key Imagee')
        ->and(stepStatuses($task))->toMatchArray(['start' => 'pending', 'routes' => 'pending'])
        ->and($task->environment->installations()->exists())->toBeFalse()
        ->and($task->environment->applicationRoutes()->of('uptime-kuma')->exists())->toBeFalse();

    expect(collect($lpod->recorded())->pluck('arguments')->filter(fn (array $arguments): bool => in_array('exec', $arguments, true)))->toBeEmpty();
    Notification::assertSentTo($task->user, ApplicationTaskFinished::class);
});

it('still counts the install when its timers could not be set up', function () {
    fakeLpod()->respond('nextcloud timers set *', new HostResult(1, '', 'nextcloud-cron.container is not one of nextcloud\'s containers'));
    $task = ApplicationTask::factory()->create([
        'application' => 'nextcloud',
        'steps' => ApplicationTask::waitingSteps([TaskStep::Files, TaskStep::Start, TaskStep::Timers]),
    ]);
    $manifest = "version: 1\nname: nextcloud\ntimers:\n  cron:\n    container: nextcloud-cron\n    on_calendar: hourly\n";

    app()->call([new InstallApplication($task, $this->files, source: [
        'repository' => 'https://github.com/foxws/quadlets', 'reference' => 'main', 'path' => 'nextcloud', 'commit' => 'a41f9c2', 'manifest' => $manifest, 'manifest_path' => '',
    ]), 'handle']);

    $task->refresh();

    expect($task->status)->toBe(ApplicationTaskStatus::Completed)
        ->and(stepStatuses($task))->toBe(['files' => 'done', 'start' => 'done', 'timers' => 'warning'])
        ->and($task->steps[2]['message'])->toContain('is not one of nextcloud\'s containers')
        ->and($task->hasWarnings())->toBeTrue();
});

it('routes the hostnames once the application is installed', function () {
    $lpod = fakeLpod();
    $task = queuedTask([TaskStep::Files, TaskStep::Start, TaskStep::Routes]);

    app()->call([new InstallApplication($task, $this->files, routes: [['role' => 'app', 'host' => 'kuma.home.arpa', 'upstream' => 'systemd-uptime-kuma:3001', 'main' => true, 'via' => null]]), 'handle']);

    expect(stepStatuses($task))->toBe(['files' => 'done', 'start' => 'done', 'routes' => 'done'])
        ->and($task->environment->applicationRoutes()->of('uptime-kuma')->sole())
        ->application->toBe('uptime-kuma')
        ->host->toBe('kuma.home.arpa');

    expect(collect($lpod->recorded())->pluck('arguments')->search(['quadlet', 'install', 'uptime-kuma', '--start', '--stdin', '--json']))
        ->toBeLessThan(collect($lpod->recorded())->pluck('arguments')->search(fn (array $arguments): bool => in_array('exec', $arguments, true)));
});

it('fails an install the worker gave up on', function () {
    $task = queuedTask([TaskStep::Files, TaskStep::Start]);
    $task->advanceTo(TaskStep::Files);

    (new InstallApplication($task, $this->files))->failed(null);

    expect($task->refresh())
        ->status->toBe(ApplicationTaskStatus::Failed)
        ->error->toBe('The install stopped before it finished.')
        ->and(stepStatuses($task))->toBe(['files' => 'failed', 'start' => 'pending']);

    Notification::assertSentTo($task->user, ApplicationTaskFinished::class);
});

it('keeps the files out of the queue in plain text', function () {
    $task = queuedTask([TaskStep::Files]);
    $files = [['name' => 'shop.env', 'content' => 'STRIPE_SECRET=sk_live_hunter2']];

    // The suite fakes the queue, so push onto the real database queue.
    app()->forgetInstance('queue');
    app('queue')->connection('database')->push(new InstallApplication($task, $files));

    expect(DB::table('jobs')->sole()->payload)->not->toContain('sk_live_hunter2');
});
