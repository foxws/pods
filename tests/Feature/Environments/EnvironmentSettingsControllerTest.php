<?php

declare(strict_types=1);

use Domain\Applications\Models\ApplicationRoute;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
use Integrations\Ssh\HostResult;
use Integrations\Ssh\Testing\FakeHostRunner;
use Modules\Web\Environments\Controllers\EnvironmentSettingsController;

beforeEach(function () {
    $this->owner = User::factory()->create()->assignRole('super-admin');
    $this->environment = Environment::factory()->create();
});

it('shows the auto-update timer and lingering of a host', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->get(action([EnvironmentSettingsController::class, 'show'], $this->environment))
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page
            ->component('Environments/EnvironmentSettings')
            ->loadDeferredProps(fn ($reload) => $reload
                ->where('settings.data.auto_update', true)
                ->where('settings.data.schedule', 'daily')
                ->where('settings.data.rollback', true)
                ->where('settings.data.linger', true)
                ->where('settings.data.editable', true)));

    $lpod->assertRan(['settings', '--json']);
});

it('falls back to the host stats, read-only, when lpod has no settings command yet', function () {
    $lpod = fakeLpod()->respond('settings --json', new HostResult(125, '', 'Error: unknown command "settings" for "lpod"'));

    $this->actingAs($this->owner)
        ->get(action([EnvironmentSettingsController::class, 'show'], $this->environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(fn ($reload) => $reload
            ->where('settings.error', null)
            ->where('settings.data.editable', false)
            ->where('settings.data.auto_update', true)
            ->where('settings.data.schedule', null)
            ->where('settings.data.linger', true)
            ->where('settings.data.quadlet_dir', '~/.config/containers/systemd')));

    $lpod->assertRan(['host', '--json']);
});

it('leaves lingering unknown when lpod host does not report it', function () {
    $host = json_decode(lpodFixture('host'), true);
    unset($host['system']);

    fakeLpod()
        ->respond('settings --json', new HostResult(125, '', 'Error: unknown command "settings" for "lpod"'))
        ->respond('host --json', json_encode($host));

    $this->actingAs($this->owner)
        ->get(action([EnvironmentSettingsController::class, 'show'], $this->environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(fn ($reload) => $reload
            ->where('settings.data.linger', null)
            ->where('settings.data.quadlet_dir', null)));
});

it('shows the error when lpod fails to read the settings', function () {
    fakeLpod()->respond('settings --json', new HostResult(1, '', 'Failed to connect to bus'));

    $this->actingAs($this->owner)
        ->get(action([EnvironmentSettingsController::class, 'show'], $this->environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(fn ($reload) => $reload
            ->where('settings.data', null)
            ->where('settings.error', fn (string $error) => str_contains($error, 'Failed to connect to bus'))));
});

it('updates the settings of a host', function () {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->from(action([EnvironmentSettingsController::class, 'show'], $this->environment))
        ->put(action([EnvironmentSettingsController::class, 'update'], $this->environment), [
            'auto_update' => true,
            'schedule' => 'Mon..Fri 04:00',
            'rollback' => false,
            'linger' => true,
        ])
        ->assertRedirect(action([EnvironmentSettingsController::class, 'show'], $this->environment))
        ->assertInertiaFlash('type', 'success');

    $lpod->assertRan(['settings', 'set', '--auto-update', 'on', '--schedule', 'Mon..Fri 04:00', '--rollback', 'off', '--linger', 'on', '--json']);
});

it('refuses a schedule that lpod could read as an option', function (string $schedule) {
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->put(action([EnvironmentSettingsController::class, 'update'], $this->environment), [
            'auto_update' => true,
            'schedule' => $schedule,
            'rollback' => true,
            'linger' => true,
        ])
        ->assertSessionHasErrors('schedule');

    $lpod->assertNothingRan();
})->with(['--help', 'daily; reboot', '$(reboot)']);

it('shows the error when lpod cannot save the settings', function () {
    fakeLpod()->respond('settings set *', new HostResult(1, '', 'Failed to enable linger'));

    $this->actingAs($this->owner)
        ->put(action([EnvironmentSettingsController::class, 'update'], $this->environment), [
            'auto_update' => false,
            'schedule' => 'daily',
            'rollback' => true,
            'linger' => true,
        ])
        ->assertRedirect()
        ->assertInertiaFlash('type', 'error');
});

it('forbids users who are not the owner', function () {
    $lpod = fakeLpod();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(action([EnvironmentSettingsController::class, 'show'], $this->environment))
        ->assertForbidden();

    $this->actingAs($user)
        ->put(action([EnvironmentSettingsController::class, 'update'], $this->environment), [
            'auto_update' => true,
            'schedule' => 'daily',
            'rollback' => true,
            'linger' => true,
        ])
        ->assertForbidden();

    $lpod->assertNothingRan();
});

/**
 * A host where Pods is installed as the pods application, with the sleep drop-in install.sh --sleep
 * writes when given.
 */
function fakePodsInstalled(?string $sleepDropIn = null): FakeHostRunner
{
    $apps = json_decode(lpodFixture('apps'), true);
    $apps['applications'][] = ['name' => 'pods', 'unit' => 'pods.service', 'kind' => 'container', 'status' => 'running'];

    $files = [['name' => 'pods.container', 'path' => '/home/blue/.config/containers/systemd/pods/pods.container', 'content' => "[Container]\nPublishPort=127.0.0.1:9393:8000\n"]];

    if ($sleepDropIn !== null) {
        $files[] = ['name' => 'pods.container.d/install-sleep.conf', 'path' => '/home/blue/.config/containers/systemd/pods/pods.container.d/install-sleep.conf', 'content' => $sleepDropIn];
    }

    return fakeLpod()
        ->respond('apps --json', json_encode($apps))
        ->respond('pods files --json', json_encode(['contract' => 1, 'files' => $files]));
}

it('shows that Pods sleeps on the local host, after how long and since when', function () {
    $environment = Environment::factory()->local()->create();
    $lpod = fakePodsInstalled("# pods-sleep: after=30min port=9494 since=2026-12-01T10:00:00Z\n[Unit]\nBindsTo=pods-socket.service\n");

    $this->actingAs($this->owner)
        ->get(action([EnvironmentSettingsController::class, 'show'], $environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('sleep', fn ($reload) => $reload
            ->where('sleep.error', null)
            ->where('sleep.data.sleeps', true)
            ->where('sleep.data.after', '30min')
            ->where('sleep.data.port', 9494)
            ->where('sleep.data.since', '2026-12-01T10:00:00Z')
            ->where('sleep.data.routed', false)));

    $lpod->assertRan(['pods', 'files', '--json']);
});

it('shows that Pods runs all the time without the sleep drop-in', function () {
    $environment = Environment::factory()->local()->create();
    fakePodsInstalled();

    $this->actingAs($this->owner)
        ->get(action([EnvironmentSettingsController::class, 'show'], $environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('sleep', fn ($reload) => $reload
            ->where('sleep.data.sleeps', false)
            ->where('sleep.data.after', null)));
});

it('warns that the proxy cannot wake a sleeping Pods that has a route', function () {
    $environment = Environment::factory()->local()->create();
    ApplicationRoute::factory()->for($environment)->create(['application' => 'pods', 'host' => 'pods.example.com']);
    fakePodsInstalled("# pods-sleep: after=15min port=9393 since=2026-12-01T10:00:00Z\n");

    $this->actingAs($this->owner)
        ->get(action([EnvironmentSettingsController::class, 'show'], $environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('sleep', fn ($reload) => $reload
            ->where('sleep.data.routed', true)));
});

it('leaves the sleep out where Pods is not installed', function () {
    $environment = Environment::factory()->local()->create();
    $lpod = fakeLpod();

    $this->actingAs($this->owner)
        ->get(action([EnvironmentSettingsController::class, 'show'], $environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('sleep', fn ($reload) => $reload
            ->where('sleep.data', null)));

    $lpod->assertRan(['apps', '--json']);
    expect(collect($lpod->recorded())->pluck('arguments'))->not->toContain(['pods', 'files', '--json']);
});

it('leaves the sleep out on a host other than the local one', function () {
    $lpod = fakePodsInstalled();

    $this->actingAs($this->owner)
        ->get(action([EnvironmentSettingsController::class, 'show'], $this->environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('sleep', fn ($reload) => $reload
            ->where('sleep.data', null)));

    $lpod->assertNothingRan();
});
