<?php

declare(strict_types=1);

use Domain\Applications\Enums\ApplicationTaskStatus;
use Domain\Applications\Models\ApplicationTask;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
use Domain\Volumes\Models\VolumeExport;
use Foundation\Settings\GeneralSettings;
use Modules\Web\Notifications\Controllers\NotificationController;

// An instance that has its owner, so guests aren't sent to the setup page.
beforeEach(fn () => User::factory()->create()->assignRole('super-admin'));

it('shares validation errors with the next inertia response', function () {
    User::factory()->create(['email' => 'test@example.com']);

    $response = $this
        ->from(route('login'))
        ->post(route('login.store'), [
            'email' => 'test@example.com',
            'password' => 'wrong-password',
        ]);

    $response->assertRedirect(route('login'));

    $this->get(route('login'))
        ->assertInertia(fn ($page) => $page->has('errors.email'));
});

it('shares the site name from the application settings', function () {
    $settings = app(GeneralSettings::class);
    $settings->site_name = 'Boilerplate Test';
    $settings->save();

    $this->get(route('login'))
        ->assertInertia(fn ($page) => $page->where('app', 'Boilerplate Test'));
});

it('shares how often host pages refresh', function () {
    $settings = app(GeneralSettings::class);
    $settings->host_refresh = 180;
    $settings->save();

    $this->get(route('login'))
        ->assertInertia(fn ($page) => $page->where('refresher', 180));
});

it('shares the labels of the enums the pages show', function (string $prop, string|int $value, string $label) {
    $this->get(route('login'))
        ->assertInertia(fn ($page) => $page->where($prop, fn ($options): bool => collect($options)->firstWhere('value', $value)['label'] === $label));
})->with([
    'a unit status' => ['unitStatuses', 'activating', 'Starting'],
    'a volume export status' => ['volumeExportStatuses', 'completed', 'Ready'],
    'a host refresh' => ['hostRefreshes', 60, 'Every minute'],
]);

it('shares the Quadlet types Pods installs, with the section of each', function () {
    $this->get(route('login'))
        ->assertInertia(fn ($page) => $page
            ->where('quadletTypes', fn ($types): bool => collect($types)->pluck('section', 'value')->all() === [
                'container' => 'Container',
                'pod' => 'Pod',
                'volume' => 'Volume',
                'network' => 'Network',
                'kube' => 'Kube',
                'image' => 'Image',
                'build' => 'Build',
            ]));
});

it('gives the auth pages relative urls, whatever scheme urls are generated with', function () {
    $this->get(route('login'))
        ->assertInertia(fn ($page) => $page
            ->where('action', '/login')
            ->where('forgotPasswordUrl', '/forgot-password'));
});

it('renders the reset password page with the token from the link', function () {
    $this->get(route('password.reset', ['token' => 'secret-token', 'email' => 'jane@example.com']))
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page
            ->component('Auth/AuthResetPassword')
            ->where('action', '/reset-password')
            ->where('token', 'secret-token')
            ->where('email', 'jane@example.com'));
});

it('shares where browsers reach reverb as the echo config', function () {
    config([
        'reverb.apps.apps.0.options.wsKey' => 'app-key',
        'reverb.apps.apps.0.options.wsHost' => 'ws.example.test',
        'reverb.apps.apps.0.options.wsPort' => 443,
        'reverb.apps.apps.0.options.wsScheme' => 'https',
    ]);

    $this->get(route('login'))
        ->assertInertia(fn ($page) => $page->where('echo', [
            'key' => 'app-key',
            'host' => 'ws.example.test',
            'port' => 443,
            'scheme' => 'https',
        ]));
});

it('shares what pods works on in the background, oldest first', function () {
    $environment = Environment::factory()->create(['name' => 'Local']);
    $admin = User::factory()->create()->assignRole('super-admin');

    $export = VolumeExport::factory()->for($environment)->create(['created_at' => now()->subMinutes(2)]);
    $task = ApplicationTask::factory()->for($environment)->create(['status' => ApplicationTaskStatus::Running, 'created_at' => now()->subMinute()]);
    ApplicationTask::factory()->for($environment)->failed()->create(['application' => 'glance']);
    ApplicationTask::factory()->for($environment)->create(['application' => 'lost', 'updated_at' => now()->subSeconds(ApplicationTask::StaleAfter + 60)]);
    VolumeExport::factory()->for($environment)->completed()->create(['volume' => 'exported']);

    $this->actingAs($admin)
        ->get(action([NotificationController::class, 'index']))
        ->assertInertia(fn ($page) => $page
            ->has('activity', 2)
            ->where('activity.0.id', "volume-export-{$export->ulid}")
            ->where('activity.0.title', 'Exporting immich-library')
            ->where('activity.0.status', 'Waiting')
            ->where('activity.0.running', false)
            ->where('activity.0.environment', $environment->ulid)
            ->where('activity.0.environment_name', 'Local')
            ->where('activity.0.url', "/environments/{$environment->ulid}/volumes")
            ->where('activity.0.task', null)
            ->where('activity.1.id', "application-task-{$task->ulid}")
            ->where('activity.1.title', 'Installing uptime-kuma')
            ->where('activity.1.running', true)
            ->where('activity.1.task.id', $task->ulid));
});

it('shares the background work with a partial reload of another prop', function () {
    ApplicationTask::factory()->create();

    $this->actingAs(User::factory()->create()->assignRole('super-admin'))
        ->get(action([NotificationController::class, 'index']))
        ->assertInertia(fn ($page) => $page
            ->reloadOnly('messages', fn ($reload) => $reload->has('activity', 1)));
});

it('shares no background work with users who may not see the hosts', function () {
    ApplicationTask::factory()->create();

    $this->actingAs(User::factory()->create())
        ->get(action([NotificationController::class, 'index']))
        ->assertInertia(fn ($page) => $page->where('activity', []));
});
