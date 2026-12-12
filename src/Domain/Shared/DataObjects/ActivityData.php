<?php

declare(strict_types=1);

namespace Domain\Shared\DataObjects;

use Domain\Applications\DataObjects\ApplicationTaskData;
use Domain\Applications\Enums\ApplicationTaskStatus;
use Domain\Applications\Models\ApplicationTask;
use Domain\Volumes\Enums\VolumeExportStatus;
use Domain\Volumes\Models\VolumeExport;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Something Pods works on in the background, as the navbar lists it: an install or a removal, or a volume export.
 */
#[TypeScript]
class ActivityData extends Data
{
    public function __construct(
        public string $id,
        public string $environment,
        public string $environment_name,
        public string $title,
        public string $status,
        public bool $running,
        public string $url,
        public string $created_at,
        public ?ApplicationTaskData $task,
    ) {}

    public static function fromTask(ApplicationTask $task): self
    {
        return new self(
            id: "application-task-{$task->getRouteKey()}",
            environment: (string) $task->environment->getRouteKey(),
            environment_name: $task->environment->name,
            title: $task->title(),
            status: $task->status->label(),
            running: $task->status === ApplicationTaskStatus::Running,
            url: $task->url(),
            created_at: $task->created_at->toDateTimeString(),
            task: ApplicationTaskData::fromModel($task),
        );
    }

    public static function fromExport(VolumeExport $export): self
    {
        return new self(
            id: "volume-export-{$export->getRouteKey()}",
            environment: (string) $export->environment->getRouteKey(),
            environment_name: $export->environment->name,
            title: __('Exporting :volume', ['volume' => $export->volume]),
            status: $export->status->label(),
            running: $export->status === VolumeExportStatus::Running,
            url: route('environments.volumes.index', $export->environment, absolute: false),
            created_at: $export->created_at->toDateTimeString(),
            task: null,
        );
    }
}
