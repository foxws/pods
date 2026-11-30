<?php

declare(strict_types=1);

namespace Domain\Quadlets\DataObjects;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A folder on the host that a bind volume of the application mounts, which the install page
 * asks for: the volumes pods.yml names whose Quadlet has Type=none, Options=bind and a Device=.
 * Another folder than its Device= goes in local drop-ins, which updates keep.
 */
#[TypeScript]
class VolumeFolderData extends Data
{
    /**
     * The drop-in Pods writes next to the volume, and next to its build.
     */
    public const string DropIn = 'folder.local.conf';

    /**
     * The keys of a build Quadlet that name paths on the host.
     */
    public const array BuildKeys = ['SetWorkingDirectory', 'File', 'IgnoreFile'];

    /**
     * A folder on the host: absolute, or in the home folder (%h/, or ~/ as typed).
     */
    public const string FolderPattern = '#^(/|%h/|~/)[A-Za-z0-9._@+/-]*$#';

    /**
     * @param  string  $folder  the volume's Device=, such as %h/projects/stry
     */
    public function __construct(
        public string $volume,
        public string $label,
        public ?string $description,
        public string $folder,
        public ?string $build,
    ) {}

    /**
     * The folders the manifest asks for, from the files about to be installed.
     *
     * @param  list<array{name: string, content: string}>  $files
     * @return list<self>
     */
    public static function fromFiles(?ManifestData $manifest, array $files): array
    {
        $folders = [];

        foreach ($manifest->volumes ?? [] as $volume) {
            $content = self::content($files, "{$volume->name}.volume");

            if ($content === null
                || self::value($content, 'Volume', 'Type') !== 'none'
                || ! in_array('bind', explode(',', (string) self::value($content, 'Volume', 'Options')), true)
            ) {
                continue;
            }

            $device = self::value($content, 'Volume', 'Device');

            if ($device === null || $device === '') {
                continue;
            }

            $folders[] = new self(
                volume: $volume->name,
                label: $volume->label ?? $volume->name,
                description: $volume->description,
                folder: $device,
                build: $volume->build,
            );
        }

        return $folders;
    }

    /**
     * Writes ~/ as %h/, which Quadlet reads as the user's home, and drops a trailing slash.
     */
    public static function normalize(string $folder): string
    {
        $folder = preg_replace('#^~/#', '%h/', $folder) ?? $folder;

        return $folder === '/' ? $folder : rtrim($folder, '/');
    }

    /**
     * The drop-ins that move the volume, and the paths of its build in the old folder, to another
     * folder. None when it's the folder the Quadlet has already.
     *
     * @param  list<array{name: string, content: string}>  $files
     * @return list<array{name: string, content: string}>
     */
    public function dropIns(string $folder, array $files): array
    {
        $folder = self::normalize($folder);

        if ($folder === $this->folder) {
            return [];
        }

        $comment = "# Written by Pods: the folder chosen for {$this->volume} when installing.\n";
        $dropIns = [[
            'name' => "{$this->volume}.volume.d/".self::DropIn,
            'content' => "{$comment}[Volume]\nDevice={$folder}\n",
        ]];

        $build = $this->build === null ? null : self::content($files, "{$this->build}.build");

        if ($build === null) {
            return $dropIns;
        }

        $lines = [];

        foreach (self::BuildKeys as $key) {
            $path = self::value($build, 'Build', $key);

            if ($path !== null && ($path === $this->folder || str_starts_with($path, "{$this->folder}/"))) {
                $lines[] = $key.'='.$folder.substr($path, strlen($this->folder));
            }
        }

        if ($lines !== []) {
            $dropIns[] = [
                'name' => "{$this->build}.build.d/".self::DropIn,
                'content' => $comment."[Build]\n".implode("\n", $lines)."\n",
            ];
        }

        return $dropIns;
    }

    /**
     * @param  list<array{name: string, content: string}>  $files
     */
    protected static function content(array $files, string $name): ?string
    {
        foreach ($files as $file) {
            if ($file['name'] === $name) {
                return $file['content'];
            }
        }

        return null;
    }

    /**
     * The last value of a key in a section of a unit file, as systemd reads it.
     */
    protected static function value(string $content, string $section, string $key): ?string
    {
        $current = null;
        $value = null;

        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            $line = trim($line);

            if (preg_match('/^\[(.+)]$/', $line, $match) === 1) {
                $current = $match[1];
            } elseif ($current === $section && preg_match('/^'.preg_quote($key, '/').'\s*=\s*(.*)$/', $line, $match) === 1) {
                $value = trim($match[1]);
            }
        }

        return $value;
    }
}
