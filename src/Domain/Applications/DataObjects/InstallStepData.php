<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Domain\Applications\Enums\InstallStep;
use Domain\Applications\Enums\InstallStepStatus;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class InstallStepData extends Data
{
    /**
     * @param  string|null  $message  why the step failed or didn't work
     */
    public function __construct(
        public InstallStep $step,
        public string $label,
        public InstallStepStatus $status,
        public ?string $message,
    ) {}

    /**
     * @param  array{step: string, status: string, message: ?string}  $entry
     */
    public static function fromEntry(array $entry): self
    {
        $step = InstallStep::from($entry['step']);

        return new self(
            step: $step,
            label: $step->label(),
            status: InstallStepStatus::from($entry['status']),
            message: $entry['message'],
        );
    }
}
