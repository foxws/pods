<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\SuspendIdleCommandData;
use Domain\Applications\DataObjects\SuspendSettingsData;
use Domain\Applications\Rules\IsSuspendTimeSpan;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\DataObjects\ManifestSuspendData;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * Moves the on-demand applications of a host from Pods 1.x to suspend, once: Pods 2.0 and lpod 5.0.0
 * no longer run anything on demand. An application with workers pauses them when it's quiet instead,
 * with its idle timeout as the quiet time and its idle check as the idle command (whose user suspend
 * doesn't take); one without runs all the time. Both run all the time again first (ondemand disable).
 *
 * The host is only marked done when nothing is left on demand. An application stays as it is while
 * Pods doesn't know the host user's home, which suspend's visits file needs, or when lpod refuses, and
 * the next run tries again. An lpod without "ondemand status" has nothing on demand.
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

        $moved = [];
        $left = false;

        foreach ($this->lpod->applications($environment) as $application) {
            try {
                $settings = $this->lpod->onDemandSettings($environment, $application->name);
            } catch (LpodException) {
                continue;
            }

            if ($settings === null) {
                continue;
            }

            if (! $this->move($environment, $application->name, $settings)) {
                $left = true;

                continue;
            }

            $moved[] = $application->name;
        }

        if (! $left) {
            $environment->forceFill(['ondemand_moved_at' => now()])->save();
        }

        return $moved;
    }

    /**
     * @param  array<string, mixed>  $settings  as "APP ondemand status" gives them
     */
    protected function move(Environment $environment, string $application, array $settings): bool
    {
        $workers = array_values(array_map(strval(...), $settings['workers'] ?? []));
        $visits = ($this->resolveVisitsFile)($environment, $application);

        if ($workers !== [] && $visits === null) {
            return false;
        }

        try {
            $this->lpod->disableOnDemand($environment, $application);

            if ($workers !== []) {
                $this->lpod->enableSuspend($environment, $application, new SuspendSettingsData(
                    containers: $workers,
                    after: $this->after((string) ($settings['idle_timeout'] ?? '')),
                    idle_command: isset($settings['idle_check']['container'], $settings['idle_check']['command'])
                        ? new SuspendIdleCommandData((string) $settings['idle_check']['container'], (string) $settings['idle_check']['command'])
                        : null,
                    visits: (string) $visits,
                ));
            }
        } catch (LpodException $exception) {
            report($exception);

            return false;
        }

        return true;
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
