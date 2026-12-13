<?php

declare(strict_types=1);

use Domain\Applications\Enums\ApplicationOperation;
use Domain\Applications\Jobs\DeliverSablierRoutes;
use Domain\Applications\Models\ApplicationRoute;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Sleep;
use Integrations\Ssh\Testing\FakeHostRunner;
use Modules\Web\Applications\Controllers\ApplicationOperationController;

beforeEach(function () {
    $this->owner = User::factory()->create()->assignRole('super-admin');
    $this->environment = Environment::factory()->create(['routes_imported_at' => now()]);
});

/**
 * The catalog's Sablier on the host, with its status as lpod reports it.
 */
function sablierOnHost(FakeHostRunner $lpod, string $status = 'running'): FakeHostRunner
{
    $payload = json_decode(lpodFixture('app-status'), true);
    $payload['application'] = [...$payload['application'], 'name' => 'sablier', 'status' => $status];

    return $lpod
        ->respond('sablier files --json', lpodFiles([
            'sablier.container' => "[Container]\nImage=docker.io/sablierapp/sablier:1.22.1\nNetwork=sablier.network\n",
            'sablier.network' => "[Network]\n",
        ]))
        ->respond('sablier status --json', json_encode($payload));
}

it('queues the routes after Pods starts or stops an application, but not after a restart', function (ApplicationOperation $operation, ?bool $started) {
    fakeLpod();

    $this->actingAs($this->owner)
        ->post(action(ApplicationOperationController::class, [$this->environment, 'sablier', $operation]))
        ->assertRedirect();

    $started === null
        ? Bus::assertNotDispatched(DeliverSablierRoutes::class)
        : Bus::assertDispatched(DeliverSablierRoutes::class, fn (DeliverSablierRoutes $job): bool => $job->application === 'sablier' && $job->started === $started);
})->with([
    'start' => [ApplicationOperation::Up, true],
    'stop' => [ApplicationOperation::Down, false],
    'force stop' => [ApplicationOperation::ForceStop, false],
    'restart' => [ApplicationOperation::Restart, null],
    'redeploy' => [ApplicationOperation::Redeploy, null],
]);

/**
 * Runs the job the way the queue worker does.
 */
function deliverSablierRoutes(Environment $environment, string $application, bool $started): void
{
    app()->call([new DeliverSablierRoutes($environment, $application, $started), 'handle']);
}

it('gives the proxy every route again once Sablier got where Pods sent it', function (string $status, bool $started) {
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'hello']);
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'immich']);
    $lpod = sablierOnHost(fakeLpod()->respond('proxy routes --json', proxyWithoutLpodRoutes()), $status);

    deliverSablierRoutes($this->environment, 'sablier', $started);

    expect(siteWrittenFor($lpod, 'hello')['file'])->toBe('hello.Caddyfile')
        ->and(siteWrittenFor($lpod, 'immich')['file'])->toBe('immich.Caddyfile');
})->with([
    'started' => ['running', true],
    'stopped' => ['inactive', false],
]);

it('waits for the unit before giving the proxy the routes, but not forever', function () {
    Sleep::fake(syncWithCarbon: true);
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'hello']);
    $lpod = sablierOnHost(fakeLpod()->respond('proxy routes --json', proxyWithoutLpodRoutes()), 'activating');

    deliverSablierRoutes($this->environment, 'sablier', started: true);

    expect(collect($lpod->recorded())->where('arguments', ['sablier', 'status', '--json'])->count())->toBeGreaterThan(1)
        ->and(siteWrittenFor($lpod, 'hello')['file'])->toBe('hello.Caddyfile');
    Sleep::assertSleptTimes(DeliverSablierRoutes::Wait / 3);
});

it('does nothing for an application that isn\'t Sablier, or a host without routes', function (bool $routes) {
    if ($routes) {
        ApplicationRoute::factory()->for($this->environment)->create(['application' => 'hello']);
    }
    $lpod = sablierOnHost(fakeLpod()->respond('proxy routes --json', proxyWithoutLpodRoutes()));

    deliverSablierRoutes($this->environment, $routes ? 'immich' : 'sablier', started: true);

    expect(collect($lpod->recorded())->pluck('arguments'))->not->toContain(['proxy', 'routes', '--json']);
})->with([
    'not Sablier' => [true],
    'no routes' => [false],
]);
