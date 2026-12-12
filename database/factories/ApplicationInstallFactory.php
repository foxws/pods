<?php

declare(strict_types=1);

namespace Database\Factories;

use Domain\Applications\Enums\ApplicationInstallStatus;
use Domain\Applications\Enums\InstallStep;
use Domain\Applications\Models\ApplicationInstall;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApplicationInstall>
 */
class ApplicationInstallFactory extends Factory
{
    protected $model = ApplicationInstall::class;

    public function definition(): array
    {
        return [
            'environment_id' => Environment::factory(),
            'user_id' => User::factory(),
            'application' => 'uptime-kuma',
            'status' => ApplicationInstallStatus::Pending,
            'steps' => ApplicationInstall::waitingSteps([InstallStep::Files, InstallStep::Start]),
        ];
    }

    public function failed(string $error = 'lpod quadlet install uptime-kuma --json failed: The files are invalid.'): static
    {
        return $this->state(fn (): array => [
            'status' => ApplicationInstallStatus::Failed,
            'error' => $error,
            'started_at' => now(),
            'finished_at' => now(),
        ]);
    }
}
