<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\SuspendIdleCommandData;
use Domain\Applications\DataObjects\SuspendSettingsData;
use Domain\Applications\Rules\IsSuspendTimeSpan;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\DataObjects\ManifestSuspendData;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\Exceptions\UnsupportedCommandException;
use Integrations\Lpod\LpodClient;

/**
 * Moves the on-demand applications of a host from Pods 1.x to suspend, once: Pods 2.0 no longer
 * runs anything on demand, and lpod 5.0.0 removes it. An application whose stored pods.yml has a
 * suspend block gets those settings. Otherwise, one with workers pauses them when it's quiet,
 * with its idle timeout as the quiet time and its idle check as the idle command, and one without
 * runs all the time. All run all the time again first (ondemand disable).
 *
 * An idle check that ran as another user is left out: suspend runs the idle command as the container's
 * default user, often root, which could leave files in storage/ the application can't write. Suspend
 * then only goes by visits.
 *
 * The suspend settings are kept on the environment before the application is taken off on-demand, so
 * a "suspend enable" that fails is tried again on the next run, when "ondemand status" no longer
 * reports the application. The host is only marked done when nothing is left: an application also
 * stays as it is while Pods doesn't know the host user's home, which suspend's visits file needs, or
 * when lpod can't be reached. An lpod without "ondemand status" has nothing on demand.
 */
class MoveOnDemandApplications
{
    public function __construct(
        protected LpodClient $lpod,
        protected ResolveVisitsFile $resolveVisitsFile,
    ) {}

    /**
     * @return list<string> the applications it moved
     *
     * @throws LpodException when the host's applications can't be read
     */
    public function once(Environment $environment): array
    {
        if ($environment->ondemand_moved_at !== null) {
            return [];
        }

        $applications = array_map(fn ($application): string => $application->name, $this->lpod->applications($environment));
        $moved = [];
        $left = false;

        $this->forgetRemoved($environment, $applications);

        foreach ($applications as $application) {
            try {
                $settings = $this->lpod->onDemandSettings($environment, $application);
            } catch (UnsupportedCommandException) {
                $settings = null;
            } catch (LpodException $exception) {
                report($exception);
                $left = true;

                continue;
            }

            if ($settings !== null && ! $this->takeOffOnDemand($environment, $application, $settings)) {
                $left = true;

                continue;
            }

            $kept = isset($environment->ondemand_moves[$application]);

            if (! $this->enableSuspend($environment, $application)) {
                $left = true;

                continue;
            }

            if ($settings !== null || $kept) {
                $moved[] = $application;
            }
        }

        if (! $left) {
            $environment->forceFill(['ondemand_moved_at' => now()])->save();
        }

        return $moved;
    }

    /**
     * Keeps the suspend settings of an application with workers, or with a suspend block in its
     * stored pods.yml, then takes it off on-demand.
     *
     * @param  array<string, mixed>  $settings  as "APP ondemand status" gives them
     */
    protected function takeOffOnDemand(Environment $environment, string $application, array $settings): bool
    {
        $manifest = $this->manifestSuspend($environment, $application);
        $workers = array_values(array_map(strval(...), $settings['workers'] ?? []));

        if ($manifest !== null || $workers !== []) {
            $visits = ($this->resolveVisitsFile)($environment, $application);

            if ($visits === null) {
                return false;
            }

            $this->keep($environment, $application, new SuspendSettingsData(
                containers: $manifest->containers ?? $workers,
                after: $manifest->after ?? $this->after((string) ($settings['idle_timeout'] ?? '')),
                idle_command: $manifest !== null ? $manifest->idle_command : $this->idleCommand($settings['idle_check'] ?? null),
                visits: $visits,
            ));
        }

        try {
            $this->lpod->disableOnDemand($environment, $application);
        } catch (LpodException $exception) {
            report($exception);

            return false;
        }

        return true;
    }

    /**
     * Turns suspend on with the settings kept for the application, if any, and forgets them.
     */
    protected function enableSuspend(Environment $environment, string $application): bool
    {
        $settings = $environment->ondemand_moves[$application] ?? null;

        if ($settings === null) {
            return true;
        }

        try {
            $this->lpod->enableSuspend($environment, $application, SuspendSettingsData::fromLpod($settings));
        } catch (LpodException $exception) {
            report($exception);

            return false;
        }

        $this->keep($environment, $application, null);

        return true;
    }

    protected function keep(Environment $environment, string $application, ?SuspendSettingsData $settings): void
    {
        $moves = $environment->ondemand_moves ?? [];

        if ($settings === null) {
            unset($moves[$application]);
        } else {
            $moves[$application] = $settings->forLpod();
        }

        $environment->forceFill(['ondemand_moves' => $moves === [] ? null : $moves])->save();
    }

    /**
     * Forgets the settings kept for applications that were removed since.
     *
     * @param  list<string>  $applications
     */
    protected function forgetRemoved(Environment $environment, array $applications): void
    {
        foreach (array_diff(array_keys($environment->ondemand_moves ?? []), $applications) as $application) {
            $this->keep($environment, $application, null);
        }
    }

    /**
     * The suspend block of the pods.yml Pods stored when it installed or last updated the application.
     * It's what the application asks for now, where the on-demand settings are from when on-demand was
     * turned on, and can name a command the application no longer has, such as stry's app:idle.
     */
    protected function manifestSuspend(Environment $environment, string $application): ?ManifestSuspendData
    {
        return $environment->installations->firstWhere('application', $application)?->manifest()?->suspend;
    }

    /**
     * The idle check as suspend's idle command, unless it ran as another user, which suspend doesn't take.
     */
    protected function idleCommand(mixed $check): ?SuspendIdleCommandData
    {
        if (! is_array($check) || ! isset($check['container'], $check['command']) || ($check['user'] ?? null)) {
            return null;
        }

        return new SuspendIdleCommandData((string) $check['container'], (string) $check['command']);
    }

    /**
     * The idle timeout as suspend takes it, or its default when suspend wouldn't, such as 1h30min.
     */
    protected function after(string $timeout): string
    {
        $seconds = IsSuspendTimeSpan::seconds($timeout);

        return $seconds !== null && $seconds >= IsSuspendTimeSpan::MinimumSeconds && $seconds <= IsSuspendTimeSpan::MaximumSeconds
            ? $timeout
            : ManifestSuspendData::DefaultAfter;
    }
}
