<?php

declare(strict_types=1);

use Domain\Applications\Enums\TaskStep;
use Domain\Applications\Models\ApplicationTask;
use Domain\Environments\Models\Environment;
use Domain\Shared\Events\ActivityChanged;
use Domain\Users\Models\User;
use Domain\Volumes\Enums\VolumeExportStatus;
use Domain\Volumes\Models\VolumeExport;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Modules\Web\Notifications\Controllers\NotificationController;
use Modules\Web\Volumes\Controllers\VolumeController;

beforeEach(function () {
    $this->owner = User::factory()->create()->assignRole('super-admin');
    $this->environment = Environment::factory()->create();
});

/**
 * Tests broadcast with the "null" driver, which authorizes every channel, so switch to Reverb
 * and register the channels again on it.
 */
function authorizeChannelsOnReverb(): void
{
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'app-key',
        'broadcasting.connections.reverb.secret' => 'app-secret',
        'broadcasting.connections.reverb.app_id' => 'app-id',
        'broadcasting.connections.reverb.options.host' => '127.0.0.1',
        'broadcasting.connections.reverb.options.port' => 1,
        'broadcasting.connections.reverb.options.scheme' => 'http',
    ]);

    Broadcast::forgetDrivers();

    require base_path('routes/channels.php');
}

/**
 * The page object of a page, as Inertia's client asks for it.
 */
function inertiaPageOf(string $url): TestResponse
{
    $version = test()->get($url)->inertiaPage()['version'];

    return test()->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => $version])->assertSuccessful();
}

it('broadcasts when a task is queued and each time it moves on', function () {
    Event::fake([ActivityChanged::class]);

    $task = ApplicationTask::factory()->for($this->environment)->create();
    $task->advanceTo(TaskStep::Files);
    $task->complete();

    Event::assertDispatchedTimes(ActivityChanged::class, 3);
    Event::assertDispatched(ActivityChanged::class, fn (ActivityChanged $event): bool => $event->broadcastWith() === ['kind' => 'application-task', 'id' => $task->ulid]
        && $event->environment->is($this->environment));
});

it('broadcasts when a volume export is queued and when it finishes', function () {
    Event::fake([ActivityChanged::class]);

    $export = VolumeExport::factory()->for($this->environment)->create();
    $export->update(['status' => VolumeExportStatus::Running]);

    Event::assertDispatchedTimes(ActivityChanged::class, 2);
    Event::assertDispatched(ActivityChanged::class, fn (ActivityChanged $event): bool => $event->broadcastWith() === ['kind' => 'volume-export', 'id' => $export->ulid]);
});

it('broadcasts on every host\'s channel and on the host\'s own', function () {
    $task = ApplicationTask::factory()->for($this->environment)->create();

    $channels = array_map(fn ($channel): string => $channel->name, ActivityChanged::ofTask($task)->broadcastOn());

    expect($channels)->toBe(['private-activity', "private-environments.{$this->environment->ulid}.activity"]);
});

it('still saves the task when the broadcaster fails', function () {
    Broadcast::extend('failing', fn () => new class extends Broadcaster
    {
        public function auth($request): mixed
        {
            return null;
        }

        public function validAuthenticationResponse($request, $result): mixed
        {
            return null;
        }

        public function broadcast(array $channels, $event, array $payload = []): void
        {
            throw new BroadcastException('Reverb is down.');
        }
    });

    config(['broadcasting.connections.failing' => ['driver' => 'failing'], 'broadcasting.default' => 'failing']);
    Broadcast::forgetDrivers();

    // Every test fakes the bus, which broadcasts go through, so let broadcasts through it.
    Bus::getFacadeRoot()->except(BroadcastEvent::class);

    $task = ApplicationTask::factory()->for($this->environment)->create();
    $task->complete();

    expect($task->fresh()->finished_at)->not->toBeNull();
});

it('lets the users who may see every host listen on the activity channel', function () {
    authorizeChannelsOnReverb();

    $this->actingAs($this->owner)
        ->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-activity'])
        ->assertSuccessful()
        ->assertJsonStructure(['auth']);
});

it('forbids other users from listening on the activity channel', function () {
    authorizeChannelsOnReverb();

    $this->actingAs(User::factory()->create())
        ->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-activity'])
        ->assertForbidden();
});

it('reloads the navbar\'s activity when it changes', function () {
    $this->actingAs($this->owner);

    inertiaPageOf(action([NotificationController::class, 'index']))
        ->assertJsonPath('liveProps.activity.listeners', [[
            'channel' => ['name' => 'activity', 'type' => 'private'],
            'events' => ['activity.changed'],
        ]]);
});

it('gives the activity of users who may not see it no listeners', function () {
    $this->actingAs(User::factory()->create());

    inertiaPageOf(action([NotificationController::class, 'index']))
        ->assertJsonMissingPath('liveProps.activity');
});

it('reloads the volume exports of a host when one of its exports changes', function () {
    fakeLpod();

    $this->actingAs($this->owner);

    inertiaPageOf(action([VolumeController::class, 'index'], $this->environment))
        ->assertJsonPath('liveProps.exports.listeners', [[
            'channel' => ['name' => "environments.{$this->environment->ulid}.activity", 'type' => 'private'],
            'events' => ['activity.changed'],
        ]]);
});
