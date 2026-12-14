<?php

declare(strict_types=1);

use Domain\Applications\Actions\RenderProxyDropIn;
use Domain\Applications\Models\ApplicationRoute;
use Domain\Applications\Models\Installation;
use Domain\Environments\Models\Environment;
use Domain\Environments\Models\ProxyConfiguration;
use Domain\Users\Models\Pin;
use Integrations\Ssh\HostResult;
use Integrations\Ssh\Testing\FakeHostRunner;

beforeEach(function () {
    $this->environment = Environment::factory()->create(['name' => 'podman-01']);
});

it('keeps an installation whose files are unchanged in sync', function () {
    $this->travelTo('2026-11-17 01:00:00');
    $installation = Installation::factory()->for($this->environment)->withFiles(lpodFixtureFiles())
        ->create(['application' => 'immich', 'checked_at' => '2026-11-16 01:00:00']);
    fakeLpod();

    $this->artisan('pods:sync')
        ->expectsOutputToContain('podman-01: 1 applications checked.')
        ->doesntExpectOutputToContain('changed outside Pods')
        ->assertSuccessful();

    expect($installation->refresh())
        ->changes->toBeNull()
        ->checked_at->toDateTimeString()->toBe('2026-11-17 01:00:00');
});

it('reports the files modified, added and removed outside Pods', function () {
    $installation = Installation::factory()->for($this->environment)->withFiles([
        'immich.pod' => "[Pod]\nPodName=immich\n",
        'immich-server.container' => lpodFixtureFiles()['immich-server.container'],
        'immich-redis.container' => "[Container]\nImage=docker.io/valkey/valkey:8\n",
    ])->create(['application' => 'immich']);
    fakeLpod()->respond('immich files --json', lpodFiles([
        'immich.pod' => "[Pod]\nPodName=immich\nPublishPort=2283:2283\n",
        'immich-server.container' => lpodFixtureFiles()['immich-server.container'],
        'immich-server.container.d/memory.conf' => "[Container]\nMemory=2g\n",
    ]));

    $this->artisan('pods:sync')
        ->expectsOutputToContain('immich has files changed outside Pods: modified immich.pod; added immich-server.container.d/memory.conf; removed immich-redis.container.')
        ->assertSuccessful();

    expect($installation->refresh()->changes)->toBe([
        'modified' => ['immich.pod'],
        'added' => ['immich-server.container.d/memory.conf'],
        'removed' => ['immich-redis.container'],
    ]);
});

it('does not count the drop-ins lpod writes itself as changes', function () {
    $installation = Installation::factory()->for($this->environment)->withFiles(lpodFixtureFiles())->create(['application' => 'immich']);
    fakeLpod()->respond('immich files --json', lpodFiles([
        ...lpodFixtureFiles(),
        'immich.pod.d/lpod-ondemand.conf' => "[Pod]\nPublishPort=127.0.0.1:12283:2283\n",
    ]));

    $this->artisan('pods:sync')->assertSuccessful();

    expect($installation->refresh()->changes)->toBeNull();
});

it('does not count the drop-ins Pods writes for the proxy\'s routes as changes', function () {
    $installation = Installation::factory()->for($this->environment)->withFiles(lpodFixtureFiles())->create(['application' => 'immich']);
    fakeLpod()->respond('immich files --json', lpodFiles([
        ...lpodFixtureFiles(),
        'immich.pod.d/pods-routes-hello.conf' => "[Pod]\nNetwork=hello.network\n",
        'immich.pod.d/pods-sablier.conf' => "[Pod]\nNetwork=sablier.network\n",
    ]));

    $this->artisan('pods:sync')->assertSuccessful();

    expect($installation->refresh()->changes)->toBeNull();
});

it('forgets an application that was removed outside Pods', function () {
    $installation = Installation::factory()->for($this->environment)->create(['application' => 'nextcloud']);
    $lpod = fakeLpod();

    $this->artisan('pods:sync')
        ->expectsOutputToContain('podman-01: nextcloud was removed outside Pods.')
        ->assertSuccessful();

    $this->assertModelMissing($installation);
    $lpod->assertRan(['apps', '--json']);
    expect(collect($lpod->recorded())->pluck('arguments')->all())->not->toContain(['nextcloud', 'files', '--json']);
});

it('forgets the pins of applications removed outside Pods, on a host without installations', function () {
    $removed = Pin::factory()->for($this->environment)->application('nextcloud')->create();
    $kept = Pin::factory()->for($this->environment)->application('immich')->create();
    fakeLpod();

    $this->artisan('pods:sync')
        ->expectsOutputToContain('podman-01: 1 pins of removed applications forgotten.')
        ->assertSuccessful();

    $this->assertModelMissing($removed);
    $this->assertModelExists($kept);
});

it('forgets the routes of applications removed outside Pods, on a host with only routes', function () {
    $removed = ApplicationRoute::factory()->for($this->environment)->create(['application' => 'nextcloud']);
    $kept = ApplicationRoute::factory()->for($this->environment)->create(['application' => 'immich']);
    fakeLpod();

    $this->artisan('pods:sync')
        ->expectsOutputToContain('podman-01: 1 routes of removed applications forgotten.')
        ->assertSuccessful();

    $this->assertModelMissing($removed);
    $this->assertModelExists($kept);
});

it('keeps the pins of a host it cannot reach', function () {
    $pin = Pin::factory()->for($this->environment)->application('nextcloud')->create();
    fakeLpod()->respond('apps --json', new HostResult(255, '', 'ssh: connect to host podman-01 port 22: Connection refused'));

    $this->artisan('pods:sync')->assertFailed();

    $this->assertModelExists($pin);
});

it('keeps the installations of a host it cannot reach', function () {
    $installation = Installation::factory()->for($this->environment)->create(['application' => 'immich']);
    fakeLpod()->respond('apps --json', new HostResult(255, '', 'ssh: connect to host podman-01 port 22: Connection refused'));

    $this->artisan('pods:sync')
        ->expectsOutputToContain('Connection refused')
        ->assertFailed();

    $this->assertModelExists($installation);
});

it('only syncs the environment it is given', function () {
    $other = Environment::factory()->create(['name' => 'podman-02']);
    Installation::factory()->for($other)->create(['application' => 'nextcloud']);
    $installation = Installation::factory()->for($this->environment)->create(['application' => 'paperless']);
    fakeLpod();

    $this->artisan('pods:sync', ['environment' => 'podman-02'])->assertSuccessful();

    $this->assertModelExists($installation);
    expect($other->installations()->count())->toBe(0);
});

it('does not count local drop-ins as changes', function () {
    $installation = Installation::factory()->for($this->environment)->withFiles(lpodFixtureFiles())->create(['application' => 'immich']);
    fakeLpod()->respond('immich files --json', lpodFiles([
        ...lpodFixtureFiles(),
        'immich-server.container.d/memory.local.conf' => "[Container]\nMemory=4g\n",
    ]));

    $this->artisan('pods:sync')->assertSuccessful();

    expect($installation->refresh()->changes)->toBeNull();
});

/**
 * A host from Pods 1.x with one application, hello, on demand as the fixture has it, or with $changes.
 *
 * @param  array<string, mixed>  $changes
 */
function onDemandHello(array $changes = []): FakeHostRunner
{
    $status = json_decode(lpodFixture('ondemand-status'), true);
    $status['ondemand'] = [...$status['ondemand'], ...$changes];

    return fakeLpod()
        ->respond('apps --json', json_encode(['contract' => 1, 'applications' => [['name' => 'hello', 'unit' => 'hello.service', 'status' => 'inactive']]]))
        ->respond('hello ondemand status --json', json_encode($status));
}

it('moves an on-demand application to suspend once, with its workers and idle timeout', function () {
    $this->environment->update(['facts' => ['home' => '/home/blue']]);
    $lpod = onDemandHello();

    $this->artisan('pods:sync')
        ->expectsOutputToContain('podman-01: hello runs all the time now, and pauses its background work when quiet instead of running on demand.')
        ->assertSuccessful();

    $commands = collect($lpod->recorded())->pluck('arguments');
    expect($commands->search(['hello', 'ondemand', 'disable', '--json']))
        ->toBeLessThan($commands->search(['hello', 'suspend', 'enable', '--stdin', '--json']))
        ->and($this->environment->refresh()->ondemand_moved_at)->not->toBeNull();
    $lpod->assertRan(fn (array $arguments, ?string $input): bool => $arguments === ['hello', 'suspend', 'enable', '--stdin', '--json'] && json_decode((string) $input, true) === [
        'containers' => ['hello-horizon'],
        'after' => '10min',
        'idle_command' => null,
        'visits' => '/home/blue/.local/state/pods/visits/hello.log',
    ]);

    fakeLpod();
    $this->artisan('pods:sync')->assertSuccessful();
});

it('only takes an application without workers off on-demand, and uses the default quiet time for one suspend wouldn\'t take', function (array $changes, bool $suspends, string $after) {
    $this->environment->update(['facts' => ['home' => '/home/blue']]);
    $lpod = onDemandHello($changes);

    $this->artisan('pods:sync')->assertSuccessful();

    $lpod->assertRan(['hello', 'ondemand', 'disable', '--json']);
    expect(collect($lpod->recorded())->pluck('arguments')->contains(['hello', 'suspend', 'enable', '--stdin', '--json']))->toBe($suspends);

    if ($suspends) {
        $lpod->assertRan(fn (array $arguments, ?string $input): bool => ($arguments[1] ?? null) === 'suspend' && json_decode((string) $input, true)['after'] === $after);
    }
})->with([
    'no workers' => [['workers' => []], false, ''],
    'a time span suspend refuses' => [['idle_timeout' => '1h30min'], true, '15min'],
]);

it('keeps an idle check that ran as the container\'s own user as the idle command', function () {
    $this->environment->update(['facts' => ['home' => '/home/blue']]);
    $lpod = onDemandHello(['idle_check' => ['container' => 'hello-horizon', 'user' => null, 'command' => 'php artisan app:idle']]);

    $this->artisan('pods:sync')->assertSuccessful();

    $lpod->assertRan(fn (array $arguments, ?string $input): bool => ($arguments[1] ?? null) === 'suspend'
        && json_decode((string) $input, true)['idle_command'] === ['container' => 'hello-horizon', 'command' => 'php artisan app:idle']);
});

it('moves an on-demand application to the suspend block of its stored pods.yml, not its on-demand settings', function () {
    $this->environment->update(['facts' => ['home' => '/home/blue']]);
    Installation::factory()->for($this->environment)->create([
        'application' => 'hello',
        'manifest' => "suspend:\n  containers: [hello-horizon]\n  after: 1h\n  idle_command:\n    container: hello-horizon\n    command: php artisan podman:idle\n",
    ]);
    $lpod = onDemandHello(['idle_check' => ['container' => 'hello-horizon', 'user' => null, 'command' => 'php artisan app:idle']]);

    $this->artisan('pods:sync')->assertSuccessful();

    $lpod->assertRan(['hello', 'ondemand', 'disable', '--json']);
    $lpod->assertRan(fn (array $arguments, ?string $input): bool => $arguments === ['hello', 'suspend', 'enable', '--stdin', '--json'] && json_decode((string) $input, true) === [
        'containers' => ['hello-horizon'],
        'after' => '1h',
        'idle_command' => ['container' => 'hello-horizon', 'command' => 'php artisan podman:idle'],
        'visits' => '/home/blue/.local/state/pods/visits/hello.log',
    ]);
});

it('turns suspend on with the kept settings on the next run when it failed after taking the application off on-demand', function () {
    $this->environment->update(['facts' => ['home' => '/home/blue']]);
    $lpod = onDemandHello()->respond('hello suspend enable --stdin --json', new HostResult(1, '', 'Error: systemctl failed'));

    $this->artisan('pods:sync')->assertSuccessful();

    expect($this->environment->refresh()->ondemand_moved_at)->toBeNull();

    $lpod->respond('hello ondemand status --json', json_encode(['contract' => 1, 'ondemand' => ['enabled' => false]]))
        ->respond('hello suspend enable --stdin --json', lpodFixture('ok'));

    $this->artisan('pods:sync')
        ->expectsOutputToContain('podman-01: hello runs all the time now')
        ->assertSuccessful();

    $lpod->assertRan(fn (array $arguments, ?string $input): bool => $arguments === ['hello', 'suspend', 'enable', '--stdin', '--json'] && json_decode((string) $input, true)['containers'] === ['hello-horizon']);
    expect($this->environment->refresh())
        ->ondemand_moves->toBeNull()
        ->ondemand_moved_at->not->toBeNull();
});

it('tries again when it cannot read whether an application is on demand', function () {
    onDemandHello()->respond('hello ondemand status --json', new HostResult(255, '', 'ssh: connect to host podman-01 port 22: Connection timed out'));

    $this->artisan('pods:sync')->assertSuccessful();

    expect($this->environment->refresh()->ondemand_moved_at)->toBeNull();
});

it('leaves an on-demand application with workers as it is while the host user\'s home is unknown, and tries again', function () {
    $lpod = onDemandHello();

    $this->artisan('pods:sync')->assertSuccessful();

    expect(collect($lpod->recorded())->pluck('arguments'))->not->toContain(['hello', 'ondemand', 'disable', '--json'])
        ->and($this->environment->refresh()->ondemand_moved_at)->toBeNull();
});

it('marks a host without on-demand applications as moved', function () {
    $lpod = fakeLpod();

    $this->artisan('pods:sync')->assertSuccessful();

    expect($this->environment->refresh()->ondemand_moved_at)->not->toBeNull()
        ->and(collect($lpod->recorded())->pluck('arguments')->pluck(1))->not->toContain('suspend');
});

it('gives a proxy from Pods 1.x the drop-in that mounts the visits folder', function () {
    ProxyConfiguration::factory()->for($this->environment)->create(['mode' => 'local']);
    $lpod = fakeLpod()->respond('pods-proxy files --json', proxyFilesFromPods1());

    $this->artisan('pods:sync')
        ->expectsOutputToContain('podman-01: Pods rewrote the proxy\'s drop-in from its settings, with the image and the visits folder they give.')
        ->assertSuccessful();

    $lpod->assertRan(['pods-proxy', 'files', 'write', RenderProxyDropIn::Name, '--stdin', '--json']);
    $lpod->assertRan(['pods-proxy', 'restart', '--json']);
});

it('moves a proxy that Pods gave caddy:2 to the Pods proxy image', function () {
    $configuration = ProxyConfiguration::factory()->for($this->environment)->create(['mode' => 'local', 'image' => null]);
    $dropIn = app(RenderProxyDropIn::class)($configuration);
    $lpod = fakeLpod()->respond('pods-proxy files --json', lpodFiles([
        'pods-proxy.container' => "[Container]\nImage=docker.io/library/caddy:2\n",
        RenderProxyDropIn::Name => str_replace('Image=ghcr.io/foxws/pods-proxy:main', 'Image=docker.io/library/caddy:2', $dropIn),
    ]));

    $this->artisan('pods:sync')->assertSuccessful();

    $lpod->assertRan(fn (array $arguments, ?string $input): bool => $arguments === ['pods-proxy', 'files', 'write', RenderProxyDropIn::Name, '--stdin', '--json']
        && $input === $dropIn
        && str_contains($input, "\nImage=ghcr.io/foxws/pods-proxy:main\n"));
    $lpod->assertRan(['pods-proxy', 'restart', '--json']);
});

it('keeps a custom proxy image on sync', function () {
    $configuration = ProxyConfiguration::factory()->for($this->environment)->create(['mode' => 'local', 'image' => 'docker.io/library/caddy:2']);
    $lpod = fakeLpod()->respond('pods-proxy files --json', lpodFiles([
        'pods-proxy.container' => "[Container]\nImage=docker.io/library/caddy:2\n",
        RenderProxyDropIn::Name => app(RenderProxyDropIn::class)($configuration),
    ]));

    $this->artisan('pods:sync')->assertSuccessful();

    expect(collect($lpod->recorded())->pluck('arguments'))
        ->not->toContain(['pods-proxy', 'files', 'write', RenderProxyDropIn::Name, '--stdin', '--json'])
        ->not->toContain(['pods-proxy', 'restart', '--json']);
});

it('gives the proxy the routes again, such as after Sablier started or stopped outside Pods', function () {
    $this->environment->update(['routes_imported_at' => now()]);
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'immich']);
    $lpod = fakeLpod()->respond('proxy routes --json', proxyWithoutLpodRoutes());

    $this->artisan('pods:sync')->assertSuccessful();

    expect(siteWrittenFor($lpod, 'immich')['file'])->toBe('immich.Caddyfile');
});
