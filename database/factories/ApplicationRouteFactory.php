<?php

declare(strict_types=1);

namespace Database\Factories;

use Domain\Applications\Models\ApplicationRoute;
use Domain\Environments\Models\Environment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApplicationRoute>
 */
class ApplicationRouteFactory extends Factory
{
    protected $model = ApplicationRoute::class;

    public function definition(): array
    {
        $application = fake()->unique()->domainWord();

        return [
            'environment_id' => Environment::factory(),
            'application' => $application,
            'role' => 'app',
            'host' => "{$application}.home.arpa",
            'upstream' => "systemd-{$application}:8000",
            'main' => true,
            'via' => null,
            'position' => 0,
        ];
    }

    /**
     * A route of the application other than its main one.
     */
    public function secondary(string $role, string $upstream): static
    {
        return $this->state(fn (array $attributes): array => [
            'role' => $role,
            'host' => "{$role}.{$attributes['application']}.home.arpa",
            'upstream' => $upstream,
            'main' => false,
            'position' => 1,
        ]);
    }
}
