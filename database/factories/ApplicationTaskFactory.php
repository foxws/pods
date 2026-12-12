<?php

declare(strict_types=1);

namespace Database\Factories;

use Domain\Applications\Enums\ApplicationTaskKind;
use Domain\Applications\Enums\ApplicationTaskStatus;
use Domain\Applications\Enums\TaskStep;
use Domain\Applications\Models\ApplicationTask;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApplicationTask>
 */
class ApplicationTaskFactory extends Factory
{
    protected $model = ApplicationTask::class;

    public function definition(): array
    {
        return [
            'environment_id' => Environment::factory(),
            'user_id' => User::factory(),
            'application' => 'uptime-kuma',
            'kind' => ApplicationTaskKind::Install,
            'status' => ApplicationTaskStatus::Pending,
            'steps' => ApplicationTask::waitingSteps([TaskStep::Files, TaskStep::Start]),
        ];
    }

    public function removal(): static
    {
        return $this->state(fn (): array => [
            'kind' => ApplicationTaskKind::Remove,
            'steps' => ApplicationTask::waitingSteps([TaskStep::Remove]),
        ]);
    }

    public function failed(string $error = 'lpod quadlet install uptime-kuma --json failed: The files are invalid.'): static
    {
        return $this->state(fn (): array => [
            'status' => ApplicationTaskStatus::Failed,
            'error' => $error,
            'started_at' => now(),
            'finished_at' => now(),
        ]);
    }
}
