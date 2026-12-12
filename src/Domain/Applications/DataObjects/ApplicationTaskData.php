<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Domain\Applications\Enums\ApplicationTaskKind;
use Domain\Applications\Enums\ApplicationTaskStatus;
use Domain\Applications\Models\ApplicationTask;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class ApplicationTaskData extends Data
{
    /**
     * @param  list<TaskStepData>  $steps
     */
    public function __construct(
        public string $id,
        public string $application,
        public ApplicationTaskKind $kind,
        public string $title,
        public ?string $summary,
        public string $url,
        public ApplicationTaskStatus $status,
        public array $steps,
        public ?string $error,
        public string $created_at,
        public ?string $finished_at,
    ) {}

    public static function fromModel(ApplicationTask $task): self
    {
        return new self(
            id: (string) $task->getRouteKey(),
            application: $task->application,
            kind: $task->kind,
            title: $task->title(),
            summary: $task->summary(),
            url: $task->url(),
            status: $task->status,
            steps: array_map(TaskStepData::fromEntry(...), $task->steps),
            error: $task->error,
            created_at: $task->created_at->toDateTimeString(),
            finished_at: $task->finished_at?->toDateTimeString(),
        );
    }
}
