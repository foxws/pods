<?php

declare(strict_types=1);

namespace Domain\Applications\Models;

use Carbon\CarbonInterface;
use Database\Factories\ApplicationInstallFactory;
use Domain\Applications\Enums\ApplicationInstallStatus;
use Domain\Applications\Enums\InstallStep;
use Domain\Applications\Enums\InstallStepStatus;
use Domain\Applications\QueryBuilders\ApplicationInstallQueryBuilder;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
use Foxws\Essentials\Casts\AsDateTime;
use Foxws\Essentials\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Attributes\RouteKey;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An install of an application that runs in a queued job, and how far it got, so the page that
 * started it can show its steps. The Installation keeps the application once it's in place.
 *
 * @property-read Environment $environment
 * @property-read User|null $user
 * @property string $application
 * @property ApplicationInstallStatus $status
 * @property list<array{step: string, status: string, message: ?string}> $steps
 * @property string|null $error
 * @property CarbonInterface|null $started_at
 * @property CarbonInterface|null $finished_at
 * @property CarbonInterface $created_at
 */
#[RouteKey('ulid')]
#[UseEloquentBuilder(ApplicationInstallQueryBuilder::class)]
class ApplicationInstall extends Model
{
    /** @use HasFactory<ApplicationInstallFactory> */
    use HasFactory;

    use HasUlid;
    use MassPrunable;

    /**
     * Seconds after which an install that hasn't moved counts as lost by its worker. Longer than an
     * install, and than a volume export the one worker may finish first (queue.connections.database.retry_after).
     */
    public const int StaleAfter = 7200;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'environment_id',
        'user_id',
        'application',
        'status',
        'steps',
        'error',
        'started_at',
        'finished_at',
    ];

    protected $attributes = [
        'status' => 'pending',
    ];

    protected function casts(): array
    {
        return [
            'status' => ApplicationInstallStatus::class,
            'steps' => 'array',
            'started_at' => AsDateTime::class,
            'finished_at' => AsDateTime::class,
            'created_at' => AsDateTime::class,
            'updated_at' => AsDateTime::class,
        ];
    }

    protected static function newFactory(): ApplicationInstallFactory
    {
        return ApplicationInstallFactory::new();
    }

    /**
     * The Installation and the notification outlast the install's own record, which is only
     * there for the page that started it.
     *
     * @return ApplicationInstallQueryBuilder<static>
     */
    public function prunable(): ApplicationInstallQueryBuilder
    {
        return static::query()->where('created_at', '<', now()->subWeek());
    }

    /**
     * @return BelongsTo<Environment, $this>
     */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The steps an install takes, all waiting.
     *
     * @param  list<InstallStep>  $steps
     * @return list<array{step: string, status: string, message: null}>
     */
    public static function waitingSteps(array $steps): array
    {
        return array_map(fn (InstallStep $step): array => [
            'step' => $step->value,
            'status' => InstallStepStatus::Pending->value,
            'message' => null,
        ], $steps);
    }

    /**
     * Finishes the step that runs, and runs the given one.
     */
    public function advanceTo(InstallStep $step): void
    {
        $this->update([
            'status' => ApplicationInstallStatus::Running,
            'started_at' => $this->started_at ?? now(),
            'steps' => $this->withSteps(function (array $entry) use ($step): array {
                return match (true) {
                    $entry['step'] === $step->value => [...$entry, 'status' => InstallStepStatus::Running->value],
                    $entry['status'] === InstallStepStatus::Running->value => [...$entry, 'status' => InstallStepStatus::Done->value],
                    default => $entry,
                };
            }),
        ]);
    }

    /**
     * Marks the step that runs as one that didn't work, while the install goes on.
     */
    public function warn(string $message): void
    {
        $this->update([
            'steps' => $this->withSteps(fn (array $entry): array => $entry['status'] === InstallStepStatus::Running->value
                ? [...$entry, 'status' => InstallStepStatus::Warning->value, 'message' => $message]
                : $entry),
        ]);
    }

    public function complete(): void
    {
        $this->update([
            'status' => ApplicationInstallStatus::Completed,
            'steps' => $this->withSteps(fn (array $entry): array => $entry['status'] === InstallStepStatus::Running->value
                ? [...$entry, 'status' => InstallStepStatus::Done->value]
                : $entry),
            'finished_at' => now(),
        ]);
    }

    public function fail(string $error): void
    {
        $this->update([
            'status' => ApplicationInstallStatus::Failed,
            'steps' => $this->withSteps(fn (array $entry): array => $entry['status'] === InstallStepStatus::Running->value
                ? [...$entry, 'status' => InstallStepStatus::Failed->value, 'message' => $error]
                : $entry),
            'error' => $error,
            'finished_at' => now(),
        ]);
    }

    public function hasWarnings(): bool
    {
        return collect($this->steps)->contains('status', InstallStepStatus::Warning->value);
    }

    /**
     * @param  callable(array{step: string, status: string, message: ?string}): array{step: string, status: string, message: ?string}  $callback
     * @return list<array{step: string, status: string, message: ?string}>
     */
    protected function withSteps(callable $callback): array
    {
        return array_map($callback, $this->steps);
    }
}
