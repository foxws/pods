<?php

declare(strict_types=1);

use Domain\Applications\Models\ApplicationRoute;
use Domain\Applications\Models\Installation;
use Domain\Containers\Enums\ContainerOperation;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
use Integrations\Ssh\HostResult;
use Modules\Web\Containers\Controllers\ContainerController;
use Modules\Web\Containers\Controllers\ContainerOperationController;
use Modules\Web\Containers\Controllers\ContainerPruneController;

beforeEach(function () {
    $this->owner = User::factory()->create()->assignRole('super-admin');
    $this->environment = Environment::factory()->create();
});

it('lists every container, including ones no quadlet manages', function () {
    fakeLpod();

    $this->actingAs($this->owner)
        ->get(action([ContainerController::class, 'index'], $this->environment))
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page
            ->component('Containers/ContainerIndex')
            ->loadDeferredProps(fn ($reload) => $reload
                ->has('containers.data', 6)
                ->where('containers.data.0.application', 'immich')
                ->where('containers.data.0.memory_limit', 4294967296)
                ->where('containers.data.1.memory_limit', null)
                ->where('containers.data.3.exit_code', 125)
                ->where('containers.data.5.name', 'reverent_hopper')
                ->where('containers.data.5.quadlet', null)
                ->where('host.data.containers_running', 12)));
});

it('lists the containers of stopped units, without an ID', function () {
    $lpod = fakeLpod()->respond('containers --json --units', lpodFixture('containers-units'));

    $this->actingAs($this->owner)
        ->get(action([ContainerController::class, 'index'], $this->environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(fn ($reload) => $reload
            ->has('containers.data', 2)
            ->where('containers.data.0.id', null)
            ->where('containers.data.0.name', 'immich-server')
            ->where('containers.data.0.state', 'inactive')
            ->where('containers.data.1.state', 'running')));

    $lpod->assertRan(['containers', '--json', '--units']);
});

it('shows a stopped unit Pods last sent through Sablier as sleeping', function (array $sleeping, string $state) {
    $this->environment->update(['sleeping_applications' => $sleeping]);
    fakeLpod()->respond('containers --json --units', lpodFixture('containers-units'));

    $this->actingAs($this->owner)
        ->get(action([ContainerController::class, 'index'], $this->environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(fn ($reload) => $reload
            ->where('containers.data.0.state', $state)
            ->where('containers.data.1.state', 'running')));
})->with([
    'its Quadlet sleeps' => [['immich' => ['immich-server.container']], 'sleeping'],
    'another Quadlet sleeps' => [['immich' => ['immich-machine-learning.container']], 'inactive'],
]);

it('lists only the containers Podman has on an lpod without --units', function () {
    $lpod = fakeLpod()->respond('containers --json --units', new HostResult(1, '', 'Error: unknown flag: --units'));

    $this->actingAs($this->owner)
        ->get(action([ContainerController::class, 'index'], $this->environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(fn ($reload) => $reload
            ->has('containers.data', 6)));

    $lpod->assertRan(['containers', '--json']);
});

it('asks to update lpod when it does not know the command yet', function () {
    fakeLpod()->respond('containers --json*', new HostResult(125, '', "Error: unknown flag: --json\nSee 'podman --help'"));

    $this->actingAs($this->owner)
        ->get(action([ContainerController::class, 'index'], $this->environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(fn ($reload) => $reload
            ->where('containers.data', null)
            ->where('containers.error', 'The lpod on this host doesn\'t support "lpod containers --json" yet. Update lpod to a release that implements the whole of contract 1.')));
});

it('shows a container with its mounts, secrets and logs', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->get(action([ContainerController::class, 'show'], [$this->environment, 'immich-server']))
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page
            ->component('Containers/ContainerShow')
            ->where('name', 'immich-server')
            ->loadDeferredProps(['default', 'details'], fn ($reload) => $reload
                ->where('container.data.container.unit', 'immich-server.service')
                ->where('container.data.memory_limit', 4294967296)
                ->has('container.data.mounts', 2)
                ->where('container.data.secrets.0', ['name' => 'immich-db-password', 'type' => 'env', 'target' => 'DB_PASSWORD'])
                ->has('logs.data', 5)
                ->where('quadlet.data.name', 'immich-server.container')));

    $lpod->assertRan(['container', 'immich-server', 'inspect', '--json']);
    $lpod->assertRan(['immich', 'files', '--json']);
});

it('shows the drop-ins of the container\'s Quadlet in the order Quadlet merges them', function () {
    $lpod = fakeLpod()->respond('immich files --json', lpodFiles([
        'immich-server.container' => "[Container]\nImage=ghcr.io/immich-app/immich-server:release\n",
        'immich-server.container.d/memory.local.conf' => "[Container]\nMemory=4G\n",
        'immich-server.container.d/lpod-timer.conf' => "[Service]\nTimeoutStartSec=600\n",
        'immich-database.container.d/memory.local.conf' => "[Container]\nMemory=1G\n",
        'immich.pod' => "[Pod]\n",
    ]));

    $this->actingAs($this->owner)
        ->get(action([ContainerController::class, 'show'], [$this->environment, 'immich-server']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(['default', 'details'], fn ($reload) => $reload
            ->where('quadlet.data.name', 'immich-server.container')
            ->has('dropIns.data', 2)
            ->where('dropIns.data.0.name', 'immich-server.container.d/lpod-timer.conf')
            ->where('dropIns.data.1.name', 'immich-server.container.d/memory.local.conf')
            ->where('dropIns.data.1.content', "[Container]\nMemory=4G\n")));

    expect(collect($lpod->recorded())->pluck('arguments')->filter(fn (array $arguments): bool => $arguments === ['immich', 'files', '--json']))
        ->toHaveCount(1);
});

it('shows no quadlet for a container started outside Quadlet', function () {
    $payload = json_decode(lpodFixture('container-inspect'), true);
    $payload['container'] = [...$payload['container'], 'name' => 'reverent_hopper', 'application' => null, 'quadlet' => null];

    $lpod = fakeLpod()->respond('container * inspect --json', json_encode($payload));

    $this->actingAs($this->owner)
        ->get(action([ContainerController::class, 'show'], [$this->environment, 'reverent_hopper']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(['default', 'details'], fn ($reload) => $reload
            ->where('quadlet.data', null)
            ->where('quadlet.error', null)
            ->where('dropIns.data', [])
            ->where('sleep.data', null)));

    expect(collect($lpod->recorded())->pluck('arguments')->filter(fn (array $arguments): bool => in_array('files', $arguments, true)))
        ->toBeEmpty();
});

it('shows the add container form with the networks, secrets and volume options to pick from', function () {
    fakeLpod();

    $this->actingAs($this->owner)
        ->get(action([ContainerController::class, 'create'], $this->environment))
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page
            ->component('Containers/ContainerCreate')
            ->where('selinuxLabels', fn ($labels): bool => collect($labels)->pluck('value')->all() === ['Z', 'z', 'none'])
            ->where('volumeModes', fn ($modes): bool => collect($modes)->pluck('value')->all() === ['rw', 'ro'])
            ->where('volumeOwnerships', fn ($ownerships): bool => collect($ownerships)->pluck('value')->all() === ['keep', 'U'])
            ->loadDeferredProps(fn ($reload) => $reload
                ->has('networks.data', 5)
                ->has('secrets.data', 6)
                ->has('applications.data', 7)));
});

it('runs a container operation', function (ContainerOperation $operation) {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->post(action(ContainerOperationController::class, [$this->environment, 'reverent_hopper', $operation]))
        ->assertRedirect()
        ->assertInertiaFlash('type', 'success');

    $lpod->assertRan(['container', 'reverent_hopper', $operation->value, '--json']);
})->with(ContainerOperation::cases());

it('flashes the error when a container operation fails', function () {
    fakeLpod()->respond('container * stop --json', new HostResult(1, '', 'Error: no container with name or ID "ghost" found'));

    $this->actingAs($this->owner)
        ->post(action(ContainerOperationController::class, [$this->environment, 'ghost', 'stop']))
        ->assertRedirect()
        ->assertInertiaFlash('type', 'error');
});

it('rejects container names that look like options', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->post("/actions/environments/{$this->environment->ulid}/containers/--all/stop")
        ->assertNotFound();

    $lpod->assertNothingRan();
});

it('forbids users who are not the owner', function () {
    $lpod = fakeLpod();

    $this->actingAs(User::factory()->create())
        ->post(action(ContainerOperationController::class, [$this->environment, 'immich-server', 'stop']))
        ->assertForbidden();

    // Someone else, with a session of their own
    $this->flushSession();
    $this->actingAs(User::factory()->create())
        ->get(action([ContainerController::class, 'index'], $this->environment))
        ->assertForbidden();

    $lpod->assertNothingRan();
});

it('only samples the stats of a container when the page asks for them', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->get(action([ContainerController::class, 'show'], [$this->environment, 'immich-server']))
        ->assertInertia(fn ($page) => $page
            ->missing('stats')
            ->reloadOnly('stats', fn ($reload) => $reload
                ->where('stats.data.cpu', 6.21)
                ->where('stats.data.memory_limit', 4294967296)
                ->where('stats.data.net_in', 812345678)
                ->where('stats.data.sampled_at', '2026-11-15T12:04:30+00:00')));

    $lpod->assertRan(['container', 'immich-server', 'stats', '--json']);
});

it('prunes the stopped containers', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->post(action(ContainerPruneController::class, $this->environment))
        ->assertRedirect()
        ->assertInertiaFlash('type', 'success');

    $lpod->assertRan(['containers', 'prune', '--json']);
});

it('forbids pruning containers for users who are not the owner', function () {
    $lpod = fakeLpod();

    $this->actingAs(User::factory()->create())
        ->post(action(ContainerPruneController::class, $this->environment))
        ->assertForbidden();

    $lpod->assertNothingRan();
});

it('offers to sleep a container on its own, and says whether a route of its own reaches it', function () {
    fakeLpod()->respond('immich files --json', lpodFiles([
        'immich-server.container' => "[Container]\nImage=ghcr.io/immich-app/immich-server:release\nContainerName=immich-server\n",
    ]));
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'immich', 'role' => 'app', 'host' => 'photos.home.arpa', 'upstream' => 'immich-server:2283', 'main' => true]);

    $this->actingAs($this->owner)
        ->get(action([ContainerController::class, 'show'], [$this->environment, 'immich-server']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(['default', 'details'], fn ($reload) => $reload
            ->where('sleep.data.application', 'immich')
            ->where('sleep.data.quadlet', 'immich-server.container')
            ->where('sleep.data.unit', null)
            ->where('sleep.data.has_route', true)));
});

it('sleeps a container in a pod with its pod, through Pods\' drop-in', function () {
    fakeLpod()->respond('immich files --json', lpodFiles([
        'immich.pod' => "[Pod]\nPodName=immich\n",
        'immich.pod.d/sleep.local.conf' => "[X-Sablier]\nEnable=true\n",
        'immich-server.container' => "[Container]\nImage=ghcr.io/immich-app/immich-server:release\nContainerName=immich-server\nPod=immich.pod\n",
    ]));

    $this->actingAs($this->owner)
        ->get(action([ContainerController::class, 'show'], [$this->environment, 'immich-server']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(['default', 'details'], fn ($reload) => $reload
            ->where('sleep.data.quadlet', 'immich.pod')
            ->where('sleep.data.unit.unit', 'immich-pod.service')
            ->where('sleep.data.unit.drop_in', 'immich.pod.d/sleep.local.conf')
            ->where('sleep.data.has_route', false)));
});

it('offers to suspend background work from its container, filled in from pods.yml', function () {
    fakeLpod()
        ->respond('immich files --json', lpodFiles([
            'immich.pod' => "[Pod]\nPodName=immich\n",
            'immich-server.container' => "[Container]\nImage=ghcr.io/immich-app/immich-server:release\nPod=immich.pod\nExec=php artisan queue:work\n",
        ]))
        ->respond('immich suspend containers --json', lpodSuspendContainers(['immich-server' => []]));
    Installation::factory()->for($this->environment)->create(['application' => 'immich', 'manifest' => <<<'YAML'
        version: 1
        name: immich
        suspend:
          containers: [immich-server]
          after: 60min
          idle_command:
            container: immich-server
            command: php artisan podman:idle
        YAML]);

    $this->actingAs($this->owner)
        ->get(action([ContainerController::class, 'show'], [$this->environment, 'immich-server']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(['default', 'details'], fn ($reload) => $reload
            ->where('suspend.data.application', 'immich')
            ->where('suspend.data.container', 'immich-server')
            ->where('suspend.data.suspend.enabled', true)
            ->where('suspend.data.suggestion.from_manifest', true)
            ->where('suspend.data.suggestion.settings.idle_command', ['container' => 'immich-server', 'command' => 'php artisan podman:idle'])));
});

it('offers no suspend for the application\'s main container, which suspend never pauses', function () {
    $status = json_decode(lpodFixture('app-status'), true);
    $status['application'] = [...$status['application'], 'kind' => 'container', 'unit' => 'immich-server.service'];
    fakeLpod()
        ->respond('immich status --json', json_encode($status))
        ->respond('immich files --json', lpodFiles([
            'immich-server.container' => "[Container]\nImage=ghcr.io/immich-app/immich-server:release\n",
        ]));

    $this->actingAs($this->owner)
        ->get(action([ContainerController::class, 'show'], [$this->environment, 'immich-server']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(['default', 'details'], fn ($reload) => $reload
            ->where('suspend.data', null)));
});
