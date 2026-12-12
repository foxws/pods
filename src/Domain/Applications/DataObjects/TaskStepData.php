<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Domain\Applications\Enums\TaskStep;
use Domain\Applications\Enums\TaskStepStatus;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TaskStepData extends Data
{
    /**
     * @param  string|null  $message  why the step failed or didn't work
     */
    public function __construct(
        public TaskStep $step,
        public string $label,
        public TaskStepStatus $status,
        public ?string $message,
    ) {}

    /**
     * @param  array{step: string, status: string, message: ?string}  $entry
     */
    public static function fromEntry(array $entry): self
    {
        $step = TaskStep::from($entry['step']);

        return new self(
            step: $step,
            label: $step->label(),
            status: TaskStepStatus::from($entry['status']),
            message: $entry['message'],
        );
    }
}
