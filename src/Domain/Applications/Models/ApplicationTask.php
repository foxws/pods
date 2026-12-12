<?php

declare(strict_types=1);

namespace Domain\Applications\Models;

use Carbon\CarbonInterface;
use Database\Factories\ApplicationTaskFactory;
use Domain\Applications\Enums\ApplicationTaskKind;
use Domain\Applications\Enums\ApplicationTaskStatus;
use Domain\Applications\Enums\TaskStep;
use Domain\Applications\Enums\TaskStepStatus;
use Domain\Applications\QueryBuilders\ApplicationTaskQueryBuilder;
use Domain\Environments\Models\Environment;
use Domain\Shared\Events\ActivityChanged;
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
 * An install or a removal of an application that runs in a queued job, and how far it got, so the
 * page that started it can show its steps. The Installation keeps an installed application.
 *
 * @property-read Environment $environment
 * @property-read User|null $user
 * @property string $application
 * @property ApplicationTaskKind $kind
 * @property ApplicationTaskStatus $status
 * @property list<array{step: string, status: string, message: ?string}> $steps
 * @property string|null $error
 * @property CarbonInterface|null $started_at
 * @property CarbonInterface|null $finished_at
 * @property CarbonInterface $created_at
 */
#[RouteKey('ulid')]
#[UseEloquentBuilder(ApplicationTaskQueryBuilder::class)]
class ApplicationTask extends Model
{
    /** @use HasFactory<ApplicationTaskFactory> */
    use HasFactory;

    use HasUlid;
    use MassPrunable;

    /**
     * Seconds after which a task that hasn't moved counts as lost by its worker. Longer than an
     * install or a removal, and than a volume export the one worker may finish first (queue.connections.database.retry_after).
     */
    public const int StaleAfter = 7200;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'environment_id',
        'user_id',
        'application',
        'kind',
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
            'kind' => ApplicationTaskKind::class,
            'status' => ApplicationTaskStatus::class,
            'steps' => 'array',
            'started_at' => AsDateTime::class,
            'finished_at' => AsDateTime::class,
            'created_at' => AsDateTime::class,
            'updated_at' => AsDateTime::class,
        ];
    }

    protected static function booted(): void
    {
        static::saved(ActivityChanged::broadcastFor(...));
    }

    protected static function newFactory(): ApplicationTaskFactory
    {
        return ApplicationTaskFactory::new();
    }

    /**
     * The Installation and the notification outlast the install's own record, which is only
     * there for the page that started it.
     *
     * @return ApplicationTaskQueryBuilder<static>
     */
    public function prunable(): ApplicationTaskQueryBuilder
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
     * @param  list<TaskStep>  $steps
     * @return list<array{step: string, status: string, message: null}>
     */
    public static function waitingSteps(array $steps): array
    {
        return array_map(fn (TaskStep $step): array => [
            'step' => $step->value,
            'status' => TaskStepStatus::Pending->value,
            'message' => null,
        ], $steps);
    }

    /**
     * Finishes the step that runs, and runs the given one.
     */
    public function advanceTo(TaskStep $step): void
    {
        $this->update([
            'status' => ApplicationTaskStatus::Running,
            'started_at' => $this->started_at ?? now(),
            'steps' => $this->withSteps(function (array $entry) use ($step): array {
                return match (true) {
                    $entry['step'] === $step->value => [...$entry, 'status' => TaskStepStatus::Running->value],
                    $entry['status'] === TaskStepStatus::Running->value => [...$entry, 'status' => TaskStepStatus::Done->value],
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
            'steps' => $this->withSteps(fn (array $entry): array => $entry['status'] === TaskStepStatus::Running->value
                ? [...$entry, 'status' => TaskStepStatus::Warning->value, 'message' => $message]
                : $entry),
        ]);
    }

    public function complete(): void
    {
        $this->update([
            'status' => ApplicationTaskStatus::Completed,
            'steps' => $this->withSteps(fn (array $entry): array => $entry['status'] === TaskStepStatus::Running->value
                ? [...$entry, 'status' => TaskStepStatus::Done->value]
                : $entry),
            'finished_at' => now(),
        ]);
    }

    public function fail(string $error): void
    {
        $this->update([
            'status' => ApplicationTaskStatus::Failed,
            'steps' => $this->withSteps(fn (array $entry): array => $entry['status'] === TaskStepStatus::Running->value
                ? [...$entry, 'status' => TaskStepStatus::Failed->value, 'message' => $error]
                : $entry),
            'error' => $error,
            'finished_at' => now(),
        ]);
    }

    public function hasWarnings(): bool
    {
        return collect($this->steps)->contains('status', TaskStepStatus::Warning->value);
    }

    /**
     * What the task does, or how it ended, for the overlay, the toast and the notification.
     */
    public function title(): string
    {
        $install = $this->kind === ApplicationTaskKind::Install;

        return match (true) {
            ! $this->status->isFinished() => $install ? __('Installing :application', ['application' => $this->application]) : __('Removing :application', ['application' => $this->application]),
            $this->status === ApplicationTaskStatus::Failed => $install ? __(':application wasn\'t installed', ['application' => $this->application]) : __(':application wasn\'t removed', ['application' => $this->application]),
            $this->hasWarnings() => $install ? __(':application is installed, but not all of it is set up', ['application' => $this->application]) : __(':application is removed, but its routes are still on the proxy', ['application' => $this->application]),
            default => $install ? __(':application is installed', ['application' => $this->application]) : __(':application is removed', ['application' => $this->application]),
        };
    }

    /**
     * How the task ended: lpod's error, the steps that didn't work, or where it happened.
     */
    public function summary(): ?string
    {
        $install = $this->kind === ApplicationTaskKind::Install;

        if (! $this->status->isFinished()) {
            return null;
        }

        if ($this->status === ApplicationTaskStatus::Failed) {
            return $this->error ?? ($install
                ? __('The install on :environment failed.', ['environment' => $this->environment->name])
                : __('The removal on :environment failed.', ['environment' => $this->environment->name]));
        }

        if ($this->hasWarnings()) {
            return collect($this->steps)
                ->where('status', TaskStepStatus::Warning->value)
                ->map(fn (array $entry): string => __(':step didn\'t work: :message', [
                    'step' => TaskStep::from($entry['step'])->label(),
                    'message' => $entry['message'],
                ]))
                ->implode(' ');
        }

        if ($install) {
            return __('Pods installed it on :environment.', ['environment' => $this->environment->name]);
        }

        return __('Pods removed it from :environment.', ['environment' => $this->environment->name]);
    }

    /**
     * Where the user goes next: an installed application's page, or else the host's applications.
     */
    public function url(): string
    {
        if ($this->kind === ApplicationTaskKind::Install && $this->status === ApplicationTaskStatus::Completed) {
            return route('environments.applications.show', [$this->environment, $this->application], absolute: false);
        }

        return route('environments.applications.index', $this->environment, absolute: false);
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
