<?php

declare(strict_types=1);

namespace Domain\Applications\Notifications;

use Domain\Applications\DataObjects\ApplicationInstallData;
use Domain\Applications\Enums\ApplicationInstallStatus;
use Domain\Applications\Enums\InstallStep;
use Domain\Applications\Enums\InstallStepStatus;
use Domain\Applications\Models\ApplicationInstall;
use Domain\Users\Enums\NotificationLevel;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the user who installed an application in the background how it went. It's kept for the
 * notifications page and broadcast to their open pages as a toast.
 */
class ApplicationInstallFinished extends Notification
{
    public function __construct(
        public ApplicationInstall $install,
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
        $install = $this->install;
        $environment = $install->environment;
        $installed = $install->status === ApplicationInstallStatus::Completed;

        return [
            'title' => match (true) {
                ! $installed => __(':application wasn\'t installed', ['application' => $install->application]),
                $install->hasWarnings() => __(':application is installed, but not all of it is set up', ['application' => $install->application]),
                default => __(':application is installed', ['application' => $install->application]),
            },
            'message' => match (true) {
                ! $installed => $install->error ?? __('The install on :environment failed.', ['environment' => $environment->name]),
                $install->hasWarnings() => $this->warnings(),
                default => __('Pods installed it on :environment.', ['environment' => $environment->name]),
            },
            'level' => match (true) {
                ! $installed => NotificationLevel::Error->value,
                $install->hasWarnings() => NotificationLevel::Warning->value,
                default => NotificationLevel::Success->value,
            },
            'url' => $installed
                ? route('environments.applications.show', [$environment, $install->application], absolute: false)
                : route('environments.applications.index', $environment, absolute: false),
            'environment' => $environment->name,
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
            'environment' => $this->install->environment->name,
            'url' => $this->toDatabase($notifiable)['url'],
            'install' => ApplicationInstallData::fromModel($this->install)->toArray(),
        ];
    }

    public function broadcastType(): string
    {
        return 'application-install.finished';
    }

    /**
     * Each step that didn't work, with lpod's reason.
     */
    protected function warnings(): string
    {
        return collect($this->install->steps)
            ->where('status', InstallStepStatus::Warning->value)
            ->map(fn (array $entry): string => trim(__(':step didn\'t work: :message', [
                'step' => InstallStep::from($entry['step'])->label(),
                'message' => $entry['message'],
            ])))
            ->implode(' ');
    }
}
