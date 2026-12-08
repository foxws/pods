<?php

declare(strict_types=1);

use Domain\Quadlets\DataObjects\ManifestData;
use Domain\Quadlets\DataObjects\ManifestSetupStepData;
use Domain\Quadlets\DataObjects\QuadletSourceData;
use Domain\Quadlets\DataObjects\VolumeFolderData;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;

/**
 * The containers a manifest names, by their Quadlet's name, for its steps, suspend and routes.
 *
 * @return list<string>
 */
function containersNamedIn(ManifestData $manifest): array
{
    return collect([...$manifest->after_install, ...$manifest->after_update])
        ->map(fn (ManifestSetupStepData $step): string => $step->container)
        ->merge($manifest->suspend?->containers ?? [])
        ->push($manifest->suspend?->idle_command?->container)
        ->merge(collect($manifest->routes)->map(fn ($route): string => (string) preg_replace('/^systemd-(.+):\d+$/', '$1', $route->upstream)))
        ->filter()
        ->unique()
        ->values()
        ->all();
}

it('reads the pods.yml of Pods\' own units and names only containers they have', function (string $manifestPath, string $unitsPath) {
    $manifest = ManifestData::fromYaml((string) file_get_contents(base_path($manifestPath)));

    expect(containersNamedIn($manifest))->not->toBeEmpty()
        ->each(fn ($container) => expect(base_path("{$unitsPath}/{$container->value}.container"))->toBeFile());
})->with([
    'production' => ['pods.yml', 'containers/quadlets/production'],
    'development' => ['containers/quadlets/development/pods.yml', 'containers/quadlets/development'],
]);

it('asks for the folder of the development checkout, and moves the build with it', function () {
    $directory = base_path('containers/quadlets/development');
    $files = collect(scandir($directory) ?: [])
        ->filter(fn (string $name): bool => is_file("{$directory}/{$name}"))
        ->map(fn (string $name): array => ['name' => $name, 'content' => (string) file_get_contents("{$directory}/{$name}")])
        ->values()
        ->all();

    $folders = VolumeFolderData::fromFiles(ManifestData::fromYaml((string) file_get_contents("{$directory}/pods.yml")), $files);

    expect($folders)->toHaveCount(1)
        ->and($folders[0]->folder)->toBe('%h/projects/pods')
        ->and(array_column($folders[0]->dropIns('~/code/pods', $files), 'content', 'name'))->toBe([
            'pods-dev-source.volume.d/folder.local.conf' => "# Written by Pods: the folder chosen for pods-dev-source when installing.\n[Volume]\nDevice=%h/code/pods\n",
            'pods-dev.build.d/folder.local.conf' => "# Written by Pods: the folder chosen for pods-dev-source when installing.\n[Build]\nSetWorkingDirectory=%h/code/pods\nFile=%h/code/pods/containers/runtimes/development/Containerfile\nIgnoreFile=%h/code/pods/containers/runtimes/development/dockerignore\n",
        ]);
});

it('installs only the proxy\'s own units from its folder, not the development drop-in', function () {
    $directory = base_path('containers/proxy');
    $files = collect(File::allFiles($directory))
        ->map(fn (SplFileInfo $file): array => ['name' => $file->getRelativePathname(), 'content' => $file->getContents()])
        ->all();

    expect(array_column(QuadletSourceData::fromLpod(['files' => $files])->quadletFiles(), 'name'))->toEqualCanonicalizing([
        'pods-proxy.container',
        'pods-proxy-config.volume',
        'pods-proxy-data.volume',
    ]);
});

it('offers the source directories that exist', function () {
    $manifest = ManifestData::fromYaml((string) file_get_contents(base_path('pods.yml')));

    expect($manifest->sources)->toHaveCount(2)
        ->each(fn ($source) => expect(base_path($source->value->path))->toBeDirectory());
});
