<?php

declare(strict_types=1);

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
        ->respond('containers --json', json_encode(['contract' => 1, 'containers' => $sablier
            ? [$container('systemd-sablier', 'docker.io/sablierapp/sablier:1.22.1', 'sablier', 'sablier.container')]
            : []]));
}

it('says which units sleep with Sablier, and whether a Sablier runs to wake them', function (bool $sablier) {
    whoamiSleeps(fakeLpod(), $sablier);

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'whoami']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('details', fn ($reload) => $reload
            ->where('sleep.data', ['units' => ['whoami.service'], 'sablier' => $sablier])));
})->with([
    'Sablier running' => [true],
    'no Sablier' => [false],
]);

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

it('shows a stopped application whose routes go through Sablier as sleeping in the lists', function (string $page) {
    $this->environment->update(['sleeping_applications' => ['vaultwarden', 'immich']]);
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
