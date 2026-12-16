<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Applications\DataObjects\SuspendContainerData;
use Domain\Applications\DataObjects\SuspendSuggestionData;
use Domain\Quadlets\DataObjects\ManifestData;
use Domain\Quadlets\DataObjects\ManifestSuspendData;

/**
 * What to suggest when the user turns suspend on: the suspend block of the stored pods.yml, or else
 * the containers whose Quadlets run background work, Laravel's queue (or Horizon). A scheduler is
 * never suggested: it barely uses anything, and a paused one skips tasks. Nor is a Vite dev server:
 * once it stops, Laravel looks for a production build, so the first page after a pause fails.
 * The containers to choose from are the ones lpod's APP suspend containers lists (every container
 * Quadlet but the main one) that no unit of the application needs (Requires=, BindsTo= and the
 * like), such as a pod's database: systemd would stop that unit with them, so lpod refuses them
 * while it keeps running, and the dialog can't know which ones will be picked.
 */
class SuggestSuspendSettings
{
    protected const string WorkerPattern = '/\bartisan\s+(queue:work|queue:listen|horizon(?::listen)?)(?=[\s"\']|$)/m';

    /**
     * @param  list<SuspendContainerData>  $containers  from LpodClient::suspendContainers()
     * @param  list<QuadletFileData>  $files  the application's files, whose Quadlets show what runs in each container
     * @param  string|null  $visits  the file the proxy writes visits to, from ResolveVisitsFile
     */
    public function __invoke(array $containers, array $files, ?ManifestData $manifest, ?string $visits): SuspendSuggestionData
    {
        $names = collect($containers)
            ->filter(fn (SuspendContainerData $container): bool => $container->pausesAlone())
            ->map(fn (SuspendContainerData $container): string => $container->name)
            ->values()
            ->all();

        if ($manifest?->suspend !== null) {
            return new SuspendSuggestionData(containers: $names, settings: $manifest->suspend, from_manifest: true, visits: $visits);
        }

        $contents = collect($files)->mapWithKeys(fn (QuadletFileData $file): array => [$file->name => $file->content]);

        $backgroundWork = array_values(array_filter(
            $names,
            fn (string $name): bool => preg_match(self::WorkerPattern, (string) $contents->get("{$name}.container", '')) === 1,
        ));

        return new SuspendSuggestionData(
            containers: $names,
            settings: new ManifestSuspendData(
                containers: $backgroundWork,
                after: ManifestSuspendData::DefaultAfter,
                idle_command: null,
            ),
            from_manifest: false,
            visits: $visits,
        );
    }
}
