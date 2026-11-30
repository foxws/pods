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
 * the containers whose Quadlets run background work, Laravel's queue (or Horizon). A scheduler is
 * never suggested: it barely uses anything, and a paused one skips tasks. Nor is a Vite dev server:
 * once it stops, Laravel looks for a production build, so the first page after a pause fails.
 * The containers to choose from are the application's container Quadlets but its main one, which
 * lpod never pauses, and the ones another unit of the application needs (Requires=, BindsTo= and
 * the like), such as its database: systemd would stop that unit with them, so lpod refuses them.
 */
class SuggestSuspendSettings
{
    protected const string WorkerPattern = '/\bartisan\s+(queue:work|queue:listen|horizon(?::listen)?)(?=[\s"\']|$)/m';

    /**
     * The [Unit] keys that name a unit the Quadlet's unit needs: systemd stops it when one of them stops.
     * The same as lpod's, which refuses to pause such a container (foxws/lpod#110).
     *
     * @var list<string>
     */
    protected const array Needs = ['Requires', 'Requisite', 'BindsTo', 'PartOf', 'StopPropagatedFrom'];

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

        $containers = array_diff_key($containers, array_flip($this->required($mainFileName, $files)));

        $names = array_map(strval(...), array_keys($containers));

        if ($manifest?->suspend !== null) {
            return new SuspendSuggestionData(containers: $names, settings: $manifest->suspend, from_manifest: true, visits: $visits);
        }

        $backgroundWork = array_filter(
            $containers,
            fn (QuadletFileData $file): bool => preg_match(self::WorkerPattern, $file->content) === 1,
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
     * The container Quadlets another unit of the application needs, by name: the ones the main
     * Quadlet or another container Quadlet names in one of Needs, such as Requires= or BindsTo=.
     * systemd stops a unit when one it needs stops, so pausing one would stop the other too, such as
     * a pod's server with its database, which the pod itself doesn't need. Every Quadlet's own needs
     * count, so a container needed through another one is too. lpod refuses the same, by what keeps
     * running (foxws/lpod#115), but the dialog can't know which ones will be picked.
     *
     * @param  list<QuadletFileData>  $files
     * @return list<string>
     */
    protected function required(string $mainFileName, array $files): array
    {
        $quadlets = array_values(array_filter(
            array_map(fn (QuadletFileData $file): string => $file->name, $files),
            fn (string $name): bool => ! str_contains($name, '.d/') && ($name === $mainFileName || str_ends_with($name, '.container')),
        ));

        $required = [];

        foreach ($quadlets as $fileName) {
            foreach ($this->dependencies($fileName, $files) as $unit) {
                if (preg_match('/^(.+)\.(container|service)$/', $unit, $match) !== 1) {
                    continue;
                }

                $quadlet = "{$match[1]}.container";

                if ($quadlet !== $fileName && in_array($quadlet, $quadlets, true) && ! in_array($match[1], $required, true)) {
                    $required[] = $match[1];
                }
            }
        }

        return $required;
    }

    /**
     * The units the Quadlet's [Unit] section names in the keys of Needs, after its drop-ins
     * (FILE.d/*.conf) in name order, where an empty value clears the list, as in systemd.
     *
     * @param  list<QuadletFileData>  $files
     * @return list<string>
     */
    protected function dependencies(string $fileName, array $files): array
    {
        $sources = collect($files)
            ->filter(fn (QuadletFileData $file): bool => $file->name === $fileName || (str_starts_with($file->name, "{$fileName}.d/") && str_ends_with($file->name, '.conf')))
            ->sortBy(fn (QuadletFileData $file): string => $file->name === $fileName ? '' : basename($file->name));

        $units = array_fill_keys(self::Needs, []);
        $key = '/^('.implode('|', self::Needs).')\s*=\s*(.*)$/';

        foreach ($sources as $file) {
            $section = null;

            foreach (preg_split('/\R/', $file->content) ?: [] as $line) {
                $line = trim($line);

                if (preg_match('/^\[(.+)]$/', $line, $match) === 1) {
                    $section = $match[1];
                } elseif ($section === 'Unit' && preg_match($key, $line, $match) === 1) {
                    $units[$match[1]] = $match[2] === '' ? [] : [...$units[$match[1]], ...preg_split('/\s+/', $match[2]) ?: []];
                }
            }
        }

        return array_merge(...array_values($units));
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
