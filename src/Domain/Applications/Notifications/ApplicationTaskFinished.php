<?php

declare(strict_types=1);

namespace Domain\Applications\Notifications;

use Domain\Applications\DataObjects\ApplicationTaskData;
use Domain\Applications\Enums\ApplicationTaskStatus;
use Domain\Applications\Models\ApplicationTask;
use Domain\Users\Enums\NotificationLevel;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the user who installed or removed an application in the background how it went. It's kept
 * for the notifications page and broadcast to their open pages as a toast.
 */
class ApplicationTaskFinished extends Notification
{
    public function __construct(
        public ApplicationTask $task,
    ) {}

    /**
     * The row is stored first, so the pages the broadcast reloads already list it.
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    /**
     * @return array{title: string, message: string, level: string, url: string, environment: string}
     */
    public function toDatabase(object $notifiable): array
    {
        $task = $this->task;

        return [
            'title' => $task->title(),
            'message' => (string) $task->summary(),
            'level' => match (true) {
                $task->status === ApplicationTaskStatus::Failed => NotificationLevel::Error->value,
                $task->hasWarnings() => NotificationLevel::Warning->value,
                default => NotificationLevel::Success->value,
            },
            'url' => $task->url(),
            'environment' => $task->environment->name,
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return (new BroadcastMessage($this->toArray($notifiable)))->onConnection('sync');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'environment' => $this->task->environment->name,
            'task' => ApplicationTaskData::fromModel($this->task)->toArray(),
        ];
    }

    public function broadcastType(): string
    {
        return 'application-task.finished';
    }
}
