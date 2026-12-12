<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Domain\Applications\Enums\ApplicationInstallStatus;
use Domain\Applications\Models\ApplicationInstall;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class ApplicationInstallData extends Data
{
    /**
     * @param  list<InstallStepData>  $steps
     */
    public function __construct(
        public string $id,
        public string $application,
        public ApplicationInstallStatus $status,
        public array $steps,
        public ?string $error,
        public string $created_at,
        public ?string $finished_at,
    ) {}

    public static function fromModel(ApplicationInstall $install): self
    {
        return new self(
            id: (string) $install->getRouteKey(),
            application: $install->application,
            status: $install->status,
            steps: array_map(InstallStepData::fromEntry(...), $install->steps),
            error: $install->error,
            created_at: $install->created_at->toDateTimeString(),
            finished_at: $install->finished_at?->toDateTimeString(),
        );
    }
}
