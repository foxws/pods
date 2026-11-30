<?php

declare(strict_types=1);

use Domain\Applications\Models\Installation;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
use Integrations\Ssh\HostResult;
use Integrations\Ssh\Testing\FakeHostRunner;
use Modules\Web\Applications\Controllers\ApplicationController;
use Modules\Web\Applications\Controllers\ApplicationFolderController;

beforeEach(function () {
    $this->owner = User::factory()->create()->assignRole('super-admin');
    $this->environment = Environment::factory()->create();

    Installation::factory()->for($this->environment)->create([
        'application' => 'stry-dev',
        'manifest' => "version: 1\nvolumes:\n  stry-dev-source:\n    label: Checkout\n    build: stry-dev\n  stry-dev-videos:\n    label: Videos\n    follows: stry-dev-source\n",
    ]);
});

/**
 * The host answers with the application's files, a bind volume of its checkout, and its status.
 *
 * @param  list<array{name: string, content: string}>  $dropIns
 * @param  string|null  $videos  the folder of a library volume that follows the checkout, when it has one
 */
function checkoutHost(array $dropIns = [], string $status = 'running', ?string $videos = null): FakeHostRunner
{
    $files = [
        ...($videos !== null ? [['name' => 'stry-dev-videos.volume', 'content' => "[Volume]\nVolumeName=stry-dev-videos\nType=none\nOptions=bind\nDevice={$videos}\n"]] : []),
        ['name' => 'stry-dev.container', 'content' => "[Container]\nImage=stry-dev.build\nVolume=stry-dev-source.volume:/app\n"],
        ['name' => 'stry-dev-source.volume', 'content' => "[Volume]\nVolumeName=stry-dev-source\nType=none\nOptions=bind\nDevice=%h/projects/stry\n"],
        ['name' => 'stry-dev.build', 'content' => "[Build]\nSetWorkingDirectory=%h/projects/stry\nFile=%h/projects/stry/Containerfile\n"],
        ...$dropIns,
    ];

    $application = json_decode(lpodFixture('app-status'), true);
    $application['application']['status'] = $status;

    return fakeLpod()
        ->respond('stry-dev down --json', lpodFixture('ok'))
        ->respond('stry-dev files --json', json_encode(['contract' => 1, 'files' => array_map(fn (array $file): array => [...$file, 'path' => "/home/blue/.config/containers/systemd/stry-dev/{$file['name']}"], $files)]))
        ->respond('stry-dev status --json', json_encode($application))
        ->respond('volumes --json', json_encode(['contract' => 1, 'volumes' => [[
            'name' => 'stry-dev-source',
            'quadlet' => 'stry-dev-source.volume',
            'driver' => 'local',
            'mountpoint' => '/home/blue/projects/stry',
            'size' => null,
            'type' => 'device',
            'containers' => ['stry-dev'],
            'applications' => ['stry-dev'],
        ], [
            'name' => 'stry-dev-videos',
            'quadlet' => 'stry-dev-videos.volume',
            'driver' => 'local',
            'mountpoint' => '/home/blue/projects/stry/storage/videos',
            'size' => null,
            'type' => 'device',
            'containers' => ['stry-dev'],
            'applications' => ['stry-dev'],
        ]]]));
}

/**
 * The lpod calls that change the application, in order.
 *
 * @return list<string>
 */
function changesRan(FakeHostRunner $lpod): array
{
    return collect($lpod->recorded())
        ->map(fn (array $call): string => implode(' ', $call['arguments']))
        ->filter(fn (string $call): bool => preg_match('/ (down|up|write|remove) |^volume rm /', $call) === 1)
        ->values()
        ->all();
}

it('shows the folder of each bind volume its pods.yml names, as its drop-in moved it', function () {
    checkoutHost([['name' => 'stry-dev-source.volume.d/folder.local.conf', 'content' => "[Volume]\nDevice=%h/Code/stry\n"]]);

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'stry-dev']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('details', fn ($reload) => $reload
            ->where('folders.data.0.volume', 'stry-dev-source')
            ->where('folders.data.0.label', 'Checkout')
            ->where('folders.data.0.folder', '%h/projects/stry')
            ->where('folders.data.0.current', '%h/Code/stry')
            ->where('folders.data.0.overridden_by', null)));
});

it('stops the application, moves the volume and its build, removes the volume and starts it again', function () {
    $lpod = checkoutHost();

    $this->actingAs($this->owner)
        ->put(action([ApplicationFolderController::class, 'update'], [$this->environment, 'stry-dev']), [
            'volume' => 'stry-dev-source',
            'folder' => '~/Code/stry',
        ])
        ->assertRedirect()
        ->assertInertiaFlash('type', 'success')
        ->assertInertiaFlash('title', 'stry-dev-source moved');

    expect(changesRan($lpod))->toBe([
        'stry-dev down --json',
        'stry-dev files write stry-dev-source.volume.d/folder.local.conf --stdin --json',
        'stry-dev files write stry-dev.build.d/folder.local.conf --stdin --json',
        'volume rm stry-dev-source --json',
        'stry-dev up --no-block --json',
    ]);

    $lpod->assertRan(fn (array $arguments, ?string $input) => ($arguments[3] ?? null) === 'stry-dev.build.d/folder.local.conf'
        && str_ends_with((string) $input, "[Build]\nSetWorkingDirectory=%h/Code/stry\nFile=%h/Code/stry/Containerfile\n"));
});

it('goes back to the Quadlet\'s folder by removing Pods\' drop-ins, and leaves a stopped application stopped', function () {
    $lpod = checkoutHost([
        ['name' => 'stry-dev-source.volume.d/folder.local.conf', 'content' => "[Volume]\nDevice=%h/Code/stry\n"],
        ['name' => 'stry-dev.build.d/folder.local.conf', 'content' => "[Build]\nSetWorkingDirectory=%h/Code/stry\n"],
    ], status: 'inactive');

    $this->actingAs($this->owner)
        ->put(action([ApplicationFolderController::class, 'update'], [$this->environment, 'stry-dev']), [
            'volume' => 'stry-dev-source',
            'folder' => '%h/projects/stry/',
        ])
        ->assertInertiaFlash('type', 'success');

    expect(changesRan($lpod))->toBe([
        'stry-dev down --json',
        'stry-dev files remove stry-dev-source.volume.d/folder.local.conf stry-dev.build.d/folder.local.conf --json',
        'volume rm stry-dev-source --json',
    ]);
});

it('refuses a volume it does not ask a folder for, or one another drop-in sets, before changing anything', function (string $volume, array $dropIns, string $message) {
    $lpod = checkoutHost($dropIns);

    $this->actingAs($this->owner)
        ->put(action([ApplicationFolderController::class, 'update'], [$this->environment, 'stry-dev']), [
            'volume' => $volume,
            'folder' => '~/Code/stry',
        ])
        ->assertInertiaFlash('type', 'error')
        ->assertInertiaFlash('description', $message);

    expect(changesRan($lpod))->toBe([]);
})->with([
    'a volume pods.yml does not name' => ['stry-dev-data', [], "stry-dev-data isn't a bind volume the pods.yml of stry-dev asks a folder for."],
    'a drop-in that sets Device= after Pods\'' => ['stry-dev-source', [['name' => 'stry-dev-source.volume.d/path.conf', 'content' => "[Volume]\nDevice=%h/src/stry\n"]], "stry-dev-source.volume.d/path.conf sets the Device= of stry-dev-source after Pods' drop-in, so a move wouldn't count. Remove it from the Quadlet files tab first."],
]);

it('refuses a folder that is not one', function (string $folder) {
    $lpod = checkoutHost();

    $this->actingAs($this->owner)
        ->put(action([ApplicationFolderController::class, 'update'], [$this->environment, 'stry-dev']), [
            'volume' => 'stry-dev-source',
            'folder' => $folder,
        ])
        ->assertSessionHasErrors('folder');

    $lpod->assertNothingRan();
})->with(['Code/stry', '%h/../etc', '%t/stry', "%h/stry\nExec=reboot"]);

it('says when the host could not move it', function () {
    checkoutHost()->respond('volume rm *', new HostResult(1, '', 'volume stry-dev-source is being used'));

    $this->actingAs($this->owner)
        ->put(action([ApplicationFolderController::class, 'update'], [$this->environment, 'stry-dev']), [
            'volume' => 'stry-dev-source',
            'folder' => '~/Code/stry',
        ])
        ->assertInertiaFlash('type', 'error')
        ->assertInertiaFlash('title', 'stry-dev-source not moved');
});

it('forbids users who may not operate the host', function () {
    $lpod = checkoutHost();

    $this->actingAs(User::factory()->create())
        ->put(action([ApplicationFolderController::class, 'update'], [$this->environment, 'stry-dev']), [
            'volume' => 'stry-dev-source',
            'folder' => '~/Code/stry',
        ])
        ->assertForbidden();

    $lpod->assertNothingRan();
});

it('moves a library that follows the checkout along, and leaves one that is elsewhere', function (string $videos, array $expected) {
    $lpod = checkoutHost(videos: $videos);

    $this->actingAs($this->owner)
        ->put(action([ApplicationFolderController::class, 'update'], [$this->environment, 'stry-dev']), [
            'volume' => 'stry-dev-source',
            'folder' => '~/Code/stry',
        ])
        ->assertInertiaFlash('type', 'success');

    expect(changesRan($lpod))->toBe([
        'stry-dev down --json',
        'stry-dev files write stry-dev-source.volume.d/folder.local.conf --stdin --json',
        'stry-dev files write stry-dev.build.d/folder.local.conf --stdin --json',
        ...$expected,
        'stry-dev up --no-block --json',
    ]);
})->with([
    'inside the checkout' => ['%h/projects/stry/storage/videos', [
        'stry-dev files write stry-dev-videos.volume.d/folder.local.conf --stdin --json',
        'volume rm stry-dev-source --json',
        'volume rm stry-dev-videos --json',
    ]],
    'elsewhere' => ['/srv/videos', ['volume rm stry-dev-source --json']],
]);

it('moves only the follower when it is moved itself', function () {
    $lpod = checkoutHost(videos: '%h/projects/stry/storage/videos');

    $this->actingAs($this->owner)
        ->put(action([ApplicationFolderController::class, 'update'], [$this->environment, 'stry-dev']), [
            'volume' => 'stry-dev-videos',
            'folder' => '/srv/videos',
        ])
        ->assertInertiaFlash('type', 'success');

    expect(changesRan($lpod))->toBe([
        'stry-dev down --json',
        'stry-dev files write stry-dev-videos.volume.d/folder.local.conf --stdin --json',
        'volume rm stry-dev-videos --json',
        'stry-dev up --no-block --json',
    ]);
});
