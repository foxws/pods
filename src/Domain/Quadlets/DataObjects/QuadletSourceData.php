<?php

declare(strict_types=1);

namespace Domain\Quadlets\DataObjects;

use Domain\Applications\Actions\SyncInstallation;
use Domain\Quadlets\Enums\QuadletType;
use Domain\Quadlets\Exceptions\InvalidManifestException;
use Domain\Quadlets\Support\UnitFile;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Quadlet files fetched from a Git repository, before they are installed, and the
 * repository's pods.yml. A pods.yml Pods can't read is reported in $manifest_error
 * instead of failing the fetch: the files can still be installed without it. The pods.yml
 * itself ($manifest_yaml) goes back with the install, so Pods can keep it.
 */
#[TypeScript]
class QuadletSourceData extends Data
{
    /**
     * The repository manifest. It's read when fetching, and never installed.
     */
    public const string ManifestFile = 'pods.yml';

    /**
     * The extensions of the files Quadlet units use, which the install page offers next to the units
     * (QuadletType).
     */
    public const array SupportingExtensions = ['env', 'yaml', 'yml'];

    /**
     * @param  list<array{name: string, content: string}>  $files
     * @param  list<VolumeFolderData>  $folders  the folders of bind volumes the install page asks for
     */
    public function __construct(
        public ?string $commit,
        public array $files,
        public ?ManifestData $manifest,
        public ?string $manifest_error,
        public ?string $manifest_yaml,
        public ?string $manifest_path,
        public array $folders = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromLpod(array $payload): self
    {
        $manifest = null;
        $manifestError = null;

        if (is_string($payload['manifest'] ?? null)) {
            try {
                $manifest = ManifestData::fromYaml($payload['manifest'], (string) ($payload['manifest_path'] ?? ''));
            } catch (InvalidManifestException $exception) {
                $manifestError = $exception->getMessage();
            }
        }

        $files = array_values(array_map(fn (array $file): array => [
            'name' => (string) $file['name'],
            'content' => (string) $file['content'],
        ], $payload['files'] ?? []));

        return new self(
            commit: $payload['commit'] ?? null,
            files: $files,
            manifest: $manifest,
            manifest_error: $manifestError,
            manifest_yaml: $manifest !== null ? $payload['manifest'] : null,
            manifest_path: $manifest !== null ? (string) ($payload['manifest_path'] ?? '') : null,
            folders: VolumeFolderData::fromFiles($manifest, $files),
        );
    }

    /**
     * The fetched files to install: the Quadlet units, the files they use, and the drop-ins next to
     * them (lpod 4.8.0), without pods.yml or the repository's other files, such as a README.md.
     * Drop-ins that belong to lpod, to Pods' proxy routes or to the host (*.local.conf) aren't a
     * repository's to install, and neither is one whose Quadlet isn't among the files.
     *
     * @return list<array{name: string, content: string}>
     */
    public function quadletFiles(): array
    {
        $installable = fn (array $file): bool => $file['name'] !== self::ManifestFile
            && self::isInstallable(pathinfo($file['name'], PATHINFO_EXTENSION));

        $quadlets = array_column(array_filter($this->files, $installable), 'name');

        return array_values(array_filter(
            $this->files,
            fn (array $file): bool => $installable($file) || (
                UnitFile::isDropIn($file['name'])
                && SyncInstallation::isTracked($file['name'])
                && in_array(UnitFile::quadletOf($file['name']), $quadlets, true)
            ),
        ));
    }

    /**
     * The images the fetched units run, to pull before they start: the Image= of each container
     * and image Quadlet, with its drop-ins read after it. A container that names an image or a
     * build Quadlet adds nothing, since the image Quadlet is in the list itself and a build has
     * nothing to pull. Neither does one with Pull=never, or a localhost/ image, which only
     * exists on the host.
     *
     * @return list<string>
     */
    public function images(): array
    {
        $files = $this->quadletFiles();
        $images = [];

        foreach ($files as $file) {
            $type = QuadletType::tryFrom(pathinfo($file['name'], PATHINFO_EXTENSION));

            if ($type !== QuadletType::Container && $type !== QuadletType::Image) {
                continue;
            }

            $image = UnitFile::effectiveValue($files, $file['name'], $type->section(), 'Image');

            if ($image === null
                || $image === ''
                || preg_match('/\.(image|build)$/', $image) === 1
                || str_starts_with($image, 'localhost/')
                || UnitFile::effectiveValue($files, $file['name'], $type->section(), 'Pull') === 'never'
            ) {
                continue;
            }

            $images[] = $image;
        }

        return array_values(array_unique($images));
    }

    protected static function isInstallable(string $extension): bool
    {
        return QuadletType::tryFrom($extension) !== null || in_array($extension, self::SupportingExtensions, true);
    }
}
