<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ApplicationData;
use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Applications\DataObjects\SuspendSuggestionData;
use Domain\Quadlets\DataObjects\ManifestData;
use Domain\Quadlets\DataObjects\ManifestSuspendData;
use Illuminate\Support\Str;

/**
 * What to suggest when the user turns suspend on: the suspend block of the stored pods.yml, or else
 * the containers whose Quadlets run background work, Laravel's queue (or Horizon) and a Vite dev
 * server. A scheduler is never suggested: it barely uses anything, and a paused one skips tasks.
 * The containers to choose from are the application's container Quadlets but its main one, which
 * lpod never pauses.
 */
class SuggestSuspendSettings
{
    protected const string WorkerPattern = '/\bartisan\s+(queue:work|queue:listen|horizon(?::listen)?)(?=[\s"\']|$)/m';

    protected const string VitePattern = '/^\s*(Exec|Environment)\s*=.*\b(vite|(npm|pnpm|yarn|bun)\s+(run\s+)?dev)\b/m';

    /**
     * @param  list<QuadletFileData>  $files
     * @param  string|null  $visits  the file the proxy writes visits to, from ResolveVisitsFile
     */
    public function __invoke(ApplicationData $application, array $files, ?ManifestData $manifest, ?string $visits): SuspendSuggestionData
    {
        $mainFileName = $this->mainFileName($application);

        /** @var array<string, QuadletFileData> $containers The containers that may pause, by name. */
        $containers = [];

        // Drop-ins (NAME.container.d/*.conf) aren't Quadlets of their own.
        foreach ($files as $file) {
            if (str_contains($file->name, '.d/') || ! str_ends_with($file->name, '.container') || $file->name === $mainFileName) {
                continue;
            }

            $containers[Str::beforeLast($file->name, '.container')] = $file;
        }

        $names = array_map(strval(...), array_keys($containers));

        if ($manifest?->suspend !== null) {
            return new SuspendSuggestionData(containers: $names, settings: $manifest->suspend, from_manifest: true, visits: $visits);
        }

        $backgroundWork = array_filter(
            $containers,
            fn (QuadletFileData $file): bool => preg_match(self::WorkerPattern, $file->content) === 1 || preg_match(self::VitePattern, $file->content) === 1,
        );

        return new SuspendSuggestionData(
            containers: $names,
            settings: new ManifestSuspendData(
                containers: array_map(strval(...), array_keys($backgroundWork)),
                after: ManifestSuspendData::DefaultAfter,
                idle_command: null,
            ),
            from_manifest: false,
            visits: $visits,
        );
    }

    /**
     * The main unit is the pod (immich-pod.service is immich.pod) or the container (hello.service is hello.container).
     */
    protected function mainFileName(ApplicationData $application): string
    {
        if ($application->kind === 'pod') {
            return Str::beforeLast($application->unit, '-pod.service').'.pod';
        }

        return Str::beforeLast($application->unit, '.service').'.container';
    }
}
