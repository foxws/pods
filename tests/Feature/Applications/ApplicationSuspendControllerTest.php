<?php

declare(strict_types=1);

use Domain\Applications\Actions\RenderProxyDropIn;
use Domain\Applications\Models\Installation;
use Domain\Environments\Models\Environment;
use Domain\Environments\Models\ProxyConfiguration;
use Domain\Users\Models\User;
use Foundation\Settings\ProxySettings;
use Illuminate\Support\Arr;
use Integrations\Ssh\HostResult;
use Modules\Web\Applications\Controllers\ApplicationController;
use Modules\Web\Applications\Controllers\ApplicationSuspendController;

beforeEach(function () {
    $this->owner = User::factory()->create()->assignRole('super-admin');
    $this->environment = Environment::factory()->create([
        'facts' => [...json_decode(lpodFixture('version'), true), 'home' => '/home/blue'],
    ]);
});

/**
 * The Quadlet files of a Laravel application with Horizon, Vite, a scheduler and Valkey, as lpod APP files prints them.
 */
function suspendableApplicationFiles(): string
{
    $file = fn (string $name, string $content): array => ['name' => $name, 'path' => "/home/blue/.config/containers/systemd/hello/{$name}", 'content' => $content];

    return json_encode(['contract' => 1, 'files' => [
        $file('hello.container', "[Container]\nImage=ghcr.io/example/hello:main\nExec=php artisan octane:start\n"),
        $file('hello.container.d/horizon.local.conf', "[Container]\nExec=php artisan horizon\n"),
        $file('hello-horizon.container', "[Container]\nEnvironment=APP_COMMAND=\"php -d variables_order=EGPCS /app/artisan horizon\"\n"),
        $file('hello-vite.container', "[Container]\nExec=pnpm run dev --host\n"),
        $file('hello-schedule.container', "[Container]\nExec=php artisan schedule:work\n"),
        $file('hello-valkey.container', "[Container]\nImage=docker.io/valkey/valkey:8\n"),
    ]]);
}

function suspendableApplicationStatus(): string
{
    $status = json_decode(lpodFixture('app-status'), true);
    $status['application'] = [...$status['application'], 'name' => 'hello', 'unit' => 'hello.service', 'kind' => 'container'];

    return json_encode($status);
}

/**
 * What the suspend dialog sends for the hello application.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function suspendForm(array $overrides = []): array
{
    return [
        'containers' => ['hello-horizon', 'hello-vite'],
        'after' => '1h 30min',
        'idle_container' => 'hello-horizon',
        'idle_command' => 'php artisan podman:idle',
        ...$overrides,
    ];
}

it('shows what suspend paused, since when, and its last decision', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'hello']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(fn ($reload) => $reload
            ->where('suspend.data.enabled', true)
            ->where('suspend.data.settings.containers', ['hello-horizon', 'hello-vite'])
            ->where('suspend.data.settings.idle_command', ['container' => 'hello-horizon', 'command' => 'php artisan podman:idle'])
            ->where('suspend.data.paused', ['hello-horizon', 'hello-vite'])
            ->where('suspend.data.paused_at', '2026-11-29T14:05:00+00:00')
            ->where('suspend.data.last', ['action' => 'keep', 'containers' => [], 'reason' => 'still quiet', 'at' => '2026-11-29T14:30:00+00:00'])));

    $lpod->assertRan(['hello', 'suspend', 'status', '--json']);
});

it('shows no settings while suspend is off', function () {
    fakeLpod()->respond('hello suspend status --json', json_encode(['contract' => 1, 'suspend' => [
        'enabled' => false, 'containers' => [], 'after' => null, 'idle_command' => null, 'visits' => null,
        'paused' => [], 'paused_at' => null, 'last' => null,
    ]]));

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'hello']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(fn ($reload) => $reload
            ->where('suspend.data.enabled', false)
            ->where('suspend.data.settings', null)
            ->where('suspend.data.last', null)));
});

it('suggests the queue worker of an application, but not Vite, its main container or scheduler', function () {
    fakeLpod()
        ->respond('hello status --json', suspendableApplicationStatus())
        ->respond('hello files --json', suspendableApplicationFiles());

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'hello']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('details', fn ($reload) => $reload
            ->where('suspendSuggestion.data.containers', ['hello-horizon', 'hello-vite', 'hello-schedule', 'hello-valkey'])
            ->where('suspendSuggestion.data.settings', ['containers' => ['hello-horizon'], 'after' => '15min', 'idle_command' => null])
            ->where('suspendSuggestion.data.from_manifest', false)
            ->where('suspendSuggestion.data.visits', '/home/blue/.local/state/pods/visits/hello.log')));
});

it('leaves out the containers the main unit needs, since pausing one would stop the application', function () {
    $files = json_decode(suspendableApplicationFiles(), true);
    $file = fn (string $name, string $content): array => ['name' => $name, 'path' => "/home/blue/.config/containers/systemd/hello/{$name}", 'content' => $content];
    $files['files'] = [
        $file('hello.container', "[Unit]\nRequires=hello-valkey.container network-online.target\n\n[Container]\nExec=php artisan octane:start\n"),
        $file('hello.container.d/database.local.conf', "[Unit]\nBindsTo=hello-pgsql.service\n"),
        $file('hello-horizon.container', "[Container]\nExec=php artisan horizon\n"),
        $file('hello-mailpit.container', "[Container]\nImage=docker.io/axllent/mailpit\n"),
        $file('hello-pgsql.container', "[Container]\nImage=docker.io/library/postgres:19\n"),
        $file('hello-valkey.container', "[Unit]\nRequires=hello-mailpit.container\n\n[Container]\nImage=docker.io/valkey/valkey:9\n"),
    ];

    fakeLpod()
        ->respond('hello status --json', suspendableApplicationStatus())
        ->respond('hello files --json', json_encode($files));

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'hello']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('details', fn ($reload) => $reload
            ->where('suspendSuggestion.data.containers', ['hello-horizon'])
            ->where('suspendSuggestion.data.settings.containers', ['hello-horizon'])));
});

it('leaves out the containers the main unit is part of, or that stop it in turn', function () {
    $files = json_decode(suspendableApplicationFiles(), true);
    $file = fn (string $name, string $content): array => ['name' => $name, 'path' => "/home/blue/.config/containers/systemd/hello/{$name}", 'content' => $content];
    $files['files'] = [
        $file('hello.container', "[Unit]\nPartOf=hello-valkey.service\n\n[Container]\nExec=php artisan octane:start\n"),
        $file('hello-horizon.container', "[Container]\nExec=php artisan horizon\n"),
        $file('hello-mailpit.container', "[Container]\nImage=docker.io/axllent/mailpit\n"),
        $file('hello-valkey.container', "[Unit]\nStopPropagatedFrom=hello-mailpit.container\n\n[Container]\nImage=docker.io/valkey/valkey:9\n"),
    ];

    fakeLpod()
        ->respond('hello status --json', suspendableApplicationStatus())
        ->respond('hello files --json', json_encode($files));

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'hello']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('details', fn ($reload) => $reload
            ->where('suspendSuggestion.data.containers', ['hello-horizon'])));
});

it('leaves out the containers another container of a pod needs, which the pod itself does not', function () {
    $status = json_decode(suspendableApplicationStatus(), true);
    $status['application'] = [...$status['application'], 'unit' => 'hello-pod.service', 'kind' => 'pod'];
    $file = fn (string $name, string $content): array => ['name' => $name, 'path' => "/home/blue/.config/containers/systemd/hello/{$name}", 'content' => $content];

    fakeLpod()
        ->respond('hello status --json', json_encode($status))
        ->respond('hello files --json', json_encode(['contract' => 1, 'files' => [
            $file('hello.pod', "[Pod]\nPodName=hello\n"),
            $file('hello-server.container', "[Unit]\nRequires=hello-db.container hello-redis.container\n\n[Container]\nPod=hello.pod\n"),
            $file('hello-db.container', "[Container]\nPod=hello.pod\n"),
            $file('hello-redis.container', "[Container]\nPod=hello.pod\n"),
            $file('hello-ml.container', "[Container]\nPod=hello.pod\n"),
        ]]));

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'hello']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('details', fn ($reload) => $reload
            ->where('suspendSuggestion.data.containers', ['hello-server', 'hello-ml'])));
});

it('suggests the suspend block of the stored pods.yml over the files', function () {
    fakeLpod()
        ->respond('hello status --json', suspendableApplicationStatus())
        ->respond('hello files --json', suspendableApplicationFiles());
    Installation::factory()->for($this->environment)->create([
        'application' => 'hello',
        'manifest' => "suspend:\n  containers: [hello-horizon]\n  after: 1h\n  idle_command:\n    container: hello-horizon\n    command: php artisan podman:idle\n",
    ]);

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'hello']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('details', fn ($reload) => $reload
            ->where('suspendSuggestion.data.from_manifest', true)
            ->where('suspendSuggestion.data.settings', [
                'containers' => ['hello-horizon'],
                'after' => '1h',
                'idle_command' => ['container' => 'hello-horizon', 'command' => 'php artisan podman:idle'],
            ])));
});

it('names no visits file while Pods does not know the host user\'s home', function (?array $facts) {
    fakeLpod();
    $this->environment->update(['facts' => $facts]);

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'hello']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('details', fn ($reload) => $reload
            ->where('suspendSuggestion.data.visits', null)));
})->with([
    'not verified yet' => [null],
    'an lpod that does not report it' => [['lpod' => '4.3.0', 'user' => 'blue']],
    'a relative home' => [['lpod' => '5.0.0', 'home' => 'home/blue']],
]);

it('puts the visits file in the directory of the proxy settings', function () {
    fakeLpod();
    $settings = app(ProxySettings::class);
    $settings->visits_directory = '/proxy//visits/';
    $settings->save();
    $this->environment->update(['facts' => ['home' => '/var/home/blue/']]);

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'hello']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('details', fn ($reload) => $reload
            ->where('suspendSuggestion.data.visits', '/var/home/blue/proxy/visits/hello.log')));
});

it('turns suspend on with the settings and the visits file on stdin', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->put(action([ApplicationSuspendController::class, 'update'], [$this->environment, 'hello']), suspendForm())
        ->assertRedirect()
        ->assertInertiaFlash('type', 'success')
        ->assertInertiaFlash('title', 'hello pauses its background work when quiet');

    $lpod->assertRan(fn (array $arguments, ?string $input): bool => $arguments === ['hello', 'suspend', 'enable', '--stdin', '--json']
        && json_decode((string) $input, true) === [
            'containers' => ['hello-horizon', 'hello-vite'],
            'after' => '1h 30min',
            'idle_command' => ['container' => 'hello-horizon', 'command' => 'php artisan podman:idle'],
            'visits' => '/home/blue/.local/state/pods/visits/hello.log',
        ]);
});

it('gives a proxy from Pods 1.x the drop-in that mounts the visits folder before turning suspend on', function () {
    ProxyConfiguration::factory()->for($this->environment)->create(['mode' => 'local']);
    $lpod = fakeLpod()->respond('pods-proxy files --json', proxyFilesFromPods1());

    $this->actingAs($this->owner)
        ->put(action([ApplicationSuspendController::class, 'update'], [$this->environment, 'hello']), suspendForm())
        ->assertInertiaFlash('type', 'success');

    $commands = collect($lpod->recorded())->pluck('arguments');
    $write = ['pods-proxy', 'files', 'write', RenderProxyDropIn::Name, '--stdin', '--json'];
    expect($commands->search($write, true))
        ->toBeLessThan($commands->search(['pods-proxy', 'restart', '--json'], true))
        ->and($commands->search(['pods-proxy', 'restart', '--json'], true))
        ->toBeLessThan($commands->search(['hello', 'suspend', 'enable', '--stdin', '--json'], true));
    $lpod->assertRan(fn (array $arguments, ?string $input): bool => $arguments === $write
        && str_contains((string) $input, 'Volume=%h/.local/state/pods/visits:/var/log/pods-visits:rw,z'));
});

it('leaves a proxy whose drop-in mounts the visits folder as it is', function () {
    $configuration = ProxyConfiguration::factory()->for($this->environment)->create(['mode' => 'local']);
    $lpod = fakeLpod()->respond('pods-proxy files --json', lpodFiles([RenderProxyDropIn::Name => app(RenderProxyDropIn::class)($configuration)]));

    $this->actingAs($this->owner)
        ->put(action([ApplicationSuspendController::class, 'update'], [$this->environment, 'hello']), suspendForm())
        ->assertInertiaFlash('type', 'success');

    expect(collect($lpod->recorded())->pluck('arguments'))
        ->not->toContain(['pods-proxy', 'files', 'write', RenderProxyDropIn::Name, '--stdin', '--json'])
        ->not->toContain(['pods-proxy', 'restart', '--json']);
});

it('sends no idle command when none is picked', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->put(action([ApplicationSuspendController::class, 'update'], [$this->environment, 'hello']), suspendForm(['idle_container' => '', 'idle_command' => '']))
        ->assertInertiaFlash('type', 'success');

    $lpod->assertRan(fn (array $arguments, ?string $input): bool => $arguments[1] === 'suspend'
        && json_decode((string) $input, true)['idle_command'] === null);
});

it('refuses to turn suspend on while Pods does not know the host user\'s home', function () {
    $lpod = fakeLpod();
    $this->environment->update(['facts' => Arr::except(json_decode(lpodFixture('version'), true), 'home')]);

    $this->actingAs($this->owner)
        ->put(action([ApplicationSuspendController::class, 'update'], [$this->environment, 'hello']), suspendForm())
        ->assertRedirect()
        ->assertInertiaFlash('type', 'error')
        ->assertInertiaFlash('title', 'Background work not paused');

    $lpod->assertNothingRan();
});

it('refuses settings lpod would refuse, without asking the host', function (array $overrides, string $field) {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->put(action([ApplicationSuspendController::class, 'update'], [$this->environment, 'hello']), suspendForm($overrides))
        ->assertInvalid($field);

    $lpod->assertNothingRan();
})->with([
    'no containers' => [['containers' => []], 'containers'],
    'more than 20 containers' => [['containers' => array_map(fn (int $number): string => "worker-{$number}", range(1, 21))], 'containers'],
    'a container twice' => [['containers' => ['hello-vite', 'hello-vite']], 'containers.0'],
    'a container that is no Quadlet name' => [['containers' => ['--rm']], 'containers.0'],
    'a quiet time under a minute' => [['after' => '30s'], 'after'],
    'a quiet time written together' => [['after' => '1h30min'], 'after'],
    'an idle command without a container' => [['idle_container' => ''], 'idle_container'],
    'an idle command of two lines' => [['idle_command' => "true\nreboot"], 'idle_command'],
]);

it('says when lpod refuses to turn suspend on', function () {
    fakeLpod()->respond('* suspend enable *', new HostResult(1, '', 'hello is the application\'s main container, which keeps running.'));

    $this->actingAs($this->owner)
        ->put(action([ApplicationSuspendController::class, 'update'], [$this->environment, 'hello']), suspendForm())
        ->assertInertiaFlash('type', 'error')
        ->assertInertiaFlash('title', 'Background work not paused')
        ->assertInertiaFlash('description', 'lpod hello suspend enable --stdin --json failed: hello is the application\'s main container, which keeps running.');
});

it('turns suspend off', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->delete(action([ApplicationSuspendController::class, 'destroy'], [$this->environment, 'hello']))
        ->assertRedirect()
        ->assertInertiaFlash('type', 'success');

    $lpod->assertRan(['hello', 'suspend', 'disable', '--json']);
});

it('forbids users who are not the owner to change suspend', function () {
    $lpod = fakeLpod();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->put(action([ApplicationSuspendController::class, 'update'], [$this->environment, 'hello']), suspendForm())
        ->assertForbidden();

    $this->actingAs($user)
        ->delete(action([ApplicationSuspendController::class, 'destroy'], [$this->environment, 'hello']))
        ->assertForbidden();

    $lpod->assertNothingRan();
});

it('suggests Horizon in its file-watching mode too', function () {
    $files = json_decode(suspendableApplicationFiles(), true);
    $files['files'][2]['content'] = "[Container]\nEnvironment=APP_COMMAND=\"php -d variables_order=EGPCS /app/artisan horizon:listen\"\n";
    fakeLpod()
        ->respond('hello status --json', suspendableApplicationStatus())
        ->respond('hello files --json', json_encode($files));

    $this->actingAs($this->owner)
        ->get(action([ApplicationController::class, 'show'], [$this->environment, 'hello']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('details', fn ($reload) => $reload
            ->where('suspendSuggestion.data.settings.containers', ['hello-horizon'])));
});
