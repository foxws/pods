<?php

declare(strict_types=1);

use Domain\Volumes\Jobs\ExportVolume;
use Domain\Volumes\Models\VolumeExport;
use Illuminate\Support\Facades\Queue;

/**
 * The idle command of the suspend block in Pods' pods.yml, which keeps the queue worker running while
 * a volume export waits or runs, on the database queue Pods uses. The tests fake the queue, which
 * counts jobs by queue, so the export goes on the default queue by name, as the database stores it.
 */
beforeEach(function () {
    config(['queue.default' => 'database']);
});

it('says Pods is idle without queued jobs', function () {
    $this->artisan('podman:idle')->assertExitCode(0);
});

it('keeps the queue busy while a volume export waits', function () {
    Queue::connection('database')->pushOn('default', new ExportVolume(VolumeExport::factory()->create()));

    $this->artisan('podman:idle')
        ->expectsOutputToContain('1 jobs on database:default')
        ->assertExitCode(1);
});
