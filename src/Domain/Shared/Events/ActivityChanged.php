<?php

declare(strict_types=1);

namespace Domain\Shared\Events;

use Domain\Applications\Models\ApplicationTask;
use Domain\Environments\Models\Environment;
use Domain\Volumes\Models\VolumeExport;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;

/**
 * Something Pods works on in the background changed: an install or a removal, or a volume export,
 * was queued, moved to its next step or finished. It broadcasts on `activity`, which the navbar's
 * `activity` prop and the steps overlay listen on, and on the host's `environments.ULID.activity`,
 * which its Volumes page listens on. It names the task or export, but carries none of its data:
 * whoever listens reads it from the database, so no step message counts against Reverb's size limit.
 * It broadcasts at once, from the request or the queue worker that saved the change, and never fails
 * that save when Reverb can't be reached (`ShouldRescue`).
 */
class ActivityChanged implements ShouldBroadcastNow, ShouldRescue
{
    use InteractsWithSockets;

    public function __construct(
        public Environment $environment,
        public string $kind,
        public string $id,
    ) {}

    public static function ofTask(ApplicationTask $task): self
    {
        return new self($task->environment, 'application-task', (string) $task->getRouteKey());
    }

    public static function ofExport(VolumeExport $export): self
    {
        return new self($export->environment, 'volume-export', (string) $export->getRouteKey());
    }

    public static function broadcastFor(ApplicationTask|VolumeExport $subject): void
    {
        event($subject instanceof ApplicationTask ? self::ofTask($subject) : self::ofExport($subject));
    }

    public static function channel(): PrivateChannel
    {
        return new PrivateChannel('activity');
    }

    public static function environmentChannel(Environment $environment): PrivateChannel
    {
        return new PrivateChannel("environments.{$environment->getRouteKey()}.activity");
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [self::channel(), self::environmentChannel($this->environment)];
    }

    public function broadcastAs(): string
    {
        return 'activity.changed';
    }

    /**
     * @return array{kind: string, id: string}
     */
    public function broadcastWith(): array
    {
        return ['kind' => $this->kind, 'id' => $this->id];
    }
}
