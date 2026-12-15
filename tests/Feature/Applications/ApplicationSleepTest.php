<?php

declare(strict_types=1);

use Domain\Applications\Models\ApplicationRoute;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
use Integrations\Ssh\Testing\FakeHostRunner;
use Modules\Web\Applications\Controllers\ApplicationController;
use Modules\Web\Applications\Controllers\ApplicationDropInController;
use Modules\Web\Applications\Controllers\ApplicationSuspendController;
use Modules\Web\Environments\Controllers\EnvironmentOverviewController;

beforeEach(function () {
    $this->owner = User::factory()->create()->assignRole('super-admin');
    $this->environment = Environment::factory()->create([
        'facts' => [...json_decode(lpodFixture('version'), true), 'home' => '/home/blue'],
    ]);
});

/**
 * A host where whoami opted in to Sablier with the preset, with Sablier running there or not.
 */
function whoamiSleeps(FakeHostRunner $lpod, bool $sablier = true): FakeHostRunner
{
    $container = fn (string $name, string $image, string $application, string $quadlet): array => [
        'id' => substr(md5($name), 0, 12), 'name' => $name, 'image' => $image, 'state' => 'running', 'health' => null, 'exit_code' => null,
        'application' => $application, 'quadlet' => $quadlet, 'unit' => str_replace('.container', '.service', $quadlet), 'pod' => null,
        'ports' => [], 'cpu' => null, 'memory' => null, 'memory_limit' => null, 'started_at' => null,
    ];

    return $lpod
        ->respond('whoami files --json', lpodFiles([
            'whoami.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\nNetwork=whoami.network\n",
            'whoami.container.d/sleep.local.conf' => "[X-Sablier]\nEnable=true\n\n[Service]\nSuccessExitStatus=2 143\n",
        ]))
        ->respond('containers --json*', json_encode(['contract' => 1, 'containers' => $sablier
            ? [$container('systemd-sablier', 'docker.io/sablierapp/sablier:1.22.1', 'sablier', 'sablier.container')]
            : []]));
}

it('says which units sleep with Sablier, what wakes them, and whether a Sablier runs', function (bool $sablier) {
    whoamiSleeps(fakeLpod(), $sablier);
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'whoami', 'role' => 'app', 'host' => 'whoami.home.arpa', 'upstream' => 'systemd-whoami:80', 'main' => true]);

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'whoami']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('details', fn ($reload) => $reload
            ->where('sleep.data', ['units' => [['quadlet' => 'whoami.container', 'unit' => 'whoami.service', 'awake' => false, 'woken_by' => ['whoami.home.arpa'], 'has_route' => true, 'drop_in' => 'whoami.container.d/sleep.local.conf']], 'sablier' => $sablier])));
})->with([
    'Sablier running' => [true],
    'no Sablier' => [false],
]);

it('wakes a unit no route of its own reaches with the main route, and leaves one its Quadlet opts in to the Quadlet files', function () {
    whoamiSleeps(fakeLpod())->respond('whoami files --json', lpodFiles([
        'whoami.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\n",
        'whoami-worker.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\n\n[X-Sablier]\nEnable=true\n",
    ]));
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'whoami', 'role' => 'app', 'host' => 'whoami.home.arpa', 'upstream' => 'systemd-whoami:80', 'main' => true]);

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'whoami']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('details', fn ($reload) => $reload
            ->where('sleep.data.units.0.quadlet', 'whoami-worker.container')
            ->where('sleep.data.units.0.woken_by', ['whoami.home.arpa'])
            ->where('sleep.data.units.0.has_route', false)
            ->where('sleep.data.units.0.drop_in', null)));
});

it('says a pod that opted in sleeps as its pod unit', function () {
    fakeLpod()
        ->respond('whoami-pod files --json', lpodFiles([
            'whoami-pod.pod' => "[Pod]\nPodName=whoami-pod\nNetwork=whoami-pod.network\n",
            'whoami-pod.pod.d/sleep.local.conf' => "[X-Sablier]\nEnable=true\n\n[Service]\nSuccessExitStatus=143\n",
            'whoami-pod-web.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\nPod=whoami-pod.pod\n\n[Service]\nSuccessExitStatus=2 143\n",
        ]))
        ->respond('containers --json*', json_encode(['contract' => 1, 'containers' => [[
            'id' => substr(md5('systemd-whoami-pod-web'), 0, 12), 'name' => 'systemd-whoami-pod-web', 'image' => 'docker.io/traefik/whoami:latest', 'state' => 'running', 'health' => null, 'exit_code' => null,
            'application' => 'whoami-pod', 'quadlet' => 'whoami-pod-web.container', 'unit' => 'whoami-pod-web.service', 'pod' => 'whoami-pod',
            'ports' => [], 'cpu' => null, 'memory' => null, 'memory_limit' => null, 'started_at' => null,
        ]]]));

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'whoami-pod']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('details', fn ($reload) => $reload
            ->where('sleep.data', ['units' => [['quadlet' => 'whoami-pod.pod', 'unit' => 'whoami-pod-pod.service', 'awake' => true, 'woken_by' => [], 'has_route' => false, 'drop_in' => 'whoami-pod.pod.d/sleep.local.conf']], 'sablier' => false])));
});

it('says an application that didn\'t opt in doesn\'t sleep', function () {
    fakeLpod();

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'immich']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('details', fn ($reload) => $reload
            ->where('sleep.data', ['units' => [], 'sablier' => false])));
});

it('suspends only the containers that don\'t sleep with Sablier', function (array $containers, string $type) {
    $lpod = whoamiSleeps(fakeLpod())->respond('whoami files --json', lpodFiles([
        'whoami.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\n",
        'whoami.container.d/sleep.local.conf' => "[X-Sablier]\nEnable=true\n",
        'whoami-queue.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\n",
    ]));

    $this->actingAs($this->owner)
        ->put(action([ApplicationSuspendController::class, 'update'], [$this->environment, 'whoami']), [
            'containers' => $containers,
            'after' => '15min',
        ])
        ->assertInertiaFlash('type', $type);

    expect(collect($lpod->recorded())->pluck('arguments')->contains(['whoami', 'suspend', 'enable', '--stdin', '--json']))->toBe($type === 'success');
})->with([
    'its worker' => [['whoami-queue'], 'success'],
    'a container that sleeps' => [['whoami', 'whoami-queue'], 'error'],
]);

it('says which containers sleep with Sablier when suspend would stop them too', function () {
    whoamiSleeps(fakeLpod());

    $this->actingAs($this->owner)
        ->put(action([ApplicationSuspendController::class, 'update'], [$this->environment, 'whoami']), ['containers' => ['whoami'], 'after' => '15min'])
        ->assertInertiaFlash('description', 'whoami sleep with Sablier already, which stops them while nobody visits. Pick other containers, or remove their [X-Sablier] drop-in first.');
});

it('refuses a drop-in that opts a container in to Sablier while suspend stops it, and takes others', function (string $quadlet, string $content, string $type) {
    $lpod = fakeLpod();
    $name = "{$quadlet}.container.d/sleep.local.conf";

    $this->actingAs($this->owner)
        ->put(action([ApplicationDropInController::class, 'update'], [$this->environment, 'hello']), [
            'name' => $name,
            'content' => $content,
        ])
        ->assertInertiaFlash('type', $type);

    expect(collect($lpod->recorded())->pluck('arguments')->contains(['hello', 'files', 'write', $name, '--stdin', '--json']))->toBe($type === 'success');
})->with([
    'a container suspend stops' => ['hello-horizon', "[X-Sablier]\nEnable=true\n", 'error'],
    'the main container' => ['hello', "[X-Sablier]\nEnable=true\n", 'success'],
    'Sablier off' => ['hello-horizon', "[X-Sablier]\nEnable=false\n", 'success'],
    'other' => ['hello-horizon', "[Container]\nMemory=1g\n", 'success'],
]);

it('refuses suspend for a container in a pod that sleeps with Sablier', function () {
    $lpod = fakeLpod()->respond('whoami files --json', lpodFiles([
        'whoami.pod' => "[Pod]\n",
        'whoami.pod.d/sleep.local.conf' => "[X-Sablier]\nEnable=true\n",
        'whoami.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\nPod=whoami.pod\n",
        'whoami-queue.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\n",
    ]));

    $this->actingAs($this->owner)
        ->put(action([ApplicationSuspendController::class, 'update'], [$this->environment, 'whoami']), ['containers' => ['whoami', 'whoami-queue'], 'after' => '15min'])
        ->assertInertiaFlash('type', 'error');

    expect(collect($lpod->recorded())->pluck('arguments')->contains(['whoami', 'suspend', 'enable', '--stdin', '--json']))->toBeFalse();
});

it('refuses a drop-in that opts a pod in to Sablier while suspend stops one of its containers', function (string $pod, string $type) {
    $lpod = fakeLpod()->respond('hello files --json', lpodFiles([
        'hello.pod' => "[Pod]\n",
        'hello-workers.pod' => "[Pod]\n",
        'hello.container' => "[Container]\nImage=docker.io/library/php:8.5\nPod=hello.pod\n",
        'hello-horizon.container' => "[Container]\nImage=docker.io/library/php:8.5\nPod=hello-workers.pod\n",
    ]));
    $name = "{$pod}.pod.d/sleep.local.conf";

    $this->actingAs($this->owner)
        ->put(action([ApplicationDropInController::class, 'update'], [$this->environment, 'hello']), [
            'name' => $name,
            'content' => "[X-Sablier]\nEnable=true\n",
        ])
        ->assertInertiaFlash('type', $type);

    expect(collect($lpod->recorded())->pluck('arguments')->contains(['hello', 'files', 'write', $name, '--stdin', '--json']))->toBe($type === 'success');
})->with([
    'a pod with a container suspend stops' => ['hello-workers', 'error'],
    'a pod without one' => ['hello', 'success'],
]);

it('shows a stopped application whose routes go through Sablier as sleeping in the lists', function (string $page) {
    $this->environment->update(['sleeping_applications' => ['vaultwarden' => ['vaultwarden.container'], 'immich' => []]]);
    $payload = json_decode(lpodFixture('apps'), true);
    $payload['applications'] = array_map(fn (array $application): array => [...$application, 'status' => $application['name'] === 'immich' ? 'running' : 'inactive'], $payload['applications']);
    fakeLpod()->respond('apps --json', json_encode($payload));

    $this->actingAs($this->owner)
        ->get($page === 'list' ? action([ApplicationController::class, 'index'], $this->environment) : action(EnvironmentOverviewController::class, $this->environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(fn ($reload) => $reload
            ->where('applications.data', fn ($applications): bool => collect($applications)->every(fn (array $application): bool => $application['status'] === match ($application['name']) {
                'vaultwarden' => 'sleeping',
                'immich' => 'running',
                default => 'inactive',
            }))));
})->with(['list', 'overview']);
