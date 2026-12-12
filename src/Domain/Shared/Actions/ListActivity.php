<?php

declare(strict_types=1);

namespace Domain\Shared\Actions;

use Domain\Applications\Models\ApplicationTask;
use Domain\Shared\DataObjects\ActivityData;
use Domain\Volumes\Models\VolumeExport;

/**
 * What Pods works on in the background on any host, oldest first: installs and removals, and
 * volume exports, that wait for a worker or run. Read from the database only, so every page can
 * show it.
 */
class ListActivity
{
    /**
     * @return list<ActivityData>
     */
    public function __invoke(): array
    {
        $tasks = ApplicationTask::query()
            ->unfinished()
            ->with('environment')
            ->get()
            ->map(ActivityData::fromTask(...));

        $exports = VolumeExport::query()
            ->unfinished()
            ->with('environment')
            ->get()
            ->map(ActivityData::fromExport(...));

        return array_values($tasks
            ->toBase()
            ->merge($exports)
            ->sortBy('created_at')
            ->all());
    }
}
