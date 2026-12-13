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

it('refuses to suspend an application that sleeps with Sablier', function () {
    $lpod = whoamiSleeps(fakeLpod());

    $this->actingAs($this->owner)
        ->put(action([ApplicationSuspendController::class, 'update'], [$this->environment, 'whoami']), [
            'containers' => ['systemd-whoami'],
            'after' => '15min',
        ])
        ->assertInertiaFlash('type', 'error')
        ->assertInertiaFlash('description', 'It sleeps with Sablier, which stops all of it while nobody visits. Remove its [X-Sablier] drop-in first to suspend its background work instead.');

    expect(collect($lpod->recorded())->pluck('arguments'))->not->toContain(['whoami', 'suspend', 'enable', '--stdin', '--json']);
});

it('refuses a drop-in that opts in to Sablier while suspend is on, and takes others', function (string $content, string $type) {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->put(action([ApplicationDropInController::class, 'update'], [$this->environment, 'hello']), [
            'name' => 'hello.container.d/sleep.local.conf',
            'content' => $content,
        ])
        ->assertInertiaFlash('type', $type);

    expect(collect($lpod->recorded())->pluck('arguments')->contains(['hello', 'files', 'write', 'hello.container.d/sleep.local.conf', '--stdin', '--json']))->toBe($type === 'success');
})->with([
    'Sablier' => ["[X-Sablier]\nEnable=true\n", 'error'],
    'Sablier off' => ["[X-Sablier]\nEnable=false\n", 'success'],
    'other' => ["[Container]\nMemory=1g\n", 'success'],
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
