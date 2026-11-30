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
     * A . or .. segment, which a folder can't have.
     */
    public const string RelativeSegmentPattern = '#(^|/)\.\.?(/|$)#';

    /**
     * @param  string  $folder  the volume's Device=, such as %h/projects/stry
     * @param  string|null  $current  the Device= a drop-in gives it instead, once installed elsewhere
     * @param  string|null  $overridden_by  a drop-in other than Pods' that sets Device= after it, so a move wouldn't count
     * @param  string|null  $follows  another of the volumes, which this one moves along with while its folder is inside that one's
     */
    public function __construct(
        public string $volume,
        public string $label,
        public ?string $description,
        public string $folder,
        public ?string $build,
        public ?string $current = null,
        public ?string $overridden_by = null,
        public ?string $follows = null,
    ) {}

    /**
     * The folder the volume mounts now: the one a drop-in gives it, or its Quadlet's.
     */
    public function currentFolder(): string
    {
        return $this->current ?? $this->folder;
    }

    /**
     * The folders the manifest asks for, from the files about to be installed, or from the
     * installed files with their drop-ins (FILE.d/*.conf, in name order, the last Device= counting).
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

            $current = null;
            $setBy = null;

            foreach (self::dropInsOf($files, "{$volume->name}.volume") as $dropIn) {
                $value = self::value($dropIn['content'], 'Volume', 'Device');

                if ($value !== null && $value !== '') {
                    $current = $value;
                    $setBy = $dropIn['name'];
                }
            }

            $folders[] = new self(
                volume: $volume->name,
                label: $volume->label ?? $volume->name,
                description: $volume->description,
                folder: $device,
                build: $volume->build,
                current: $current !== null && $current !== $device ? $current : null,
                overridden_by: $setBy !== null && $setBy !== "{$volume->name}.volume.d/".self::DropIn ? $setBy : null,
                follows: $volume->follows,
            );
        }

        return $folders;
    }

    /**
     * The folders chosen, by volume, with the volumes that follow a moved one and were in its
     * folder moved along, to the same place inside the new folder. A folder chosen for a
     * follower itself wins.
     *
     * @param  list<self>  $folders
     * @param  array<string, string>  $chosen
     * @return array<string, string>
     */
    public static function withFollowers(array $folders, array $chosen): array
    {
        $chosen = array_map(self::normalize(...), $chosen);
        $byVolume = collect($folders)->keyBy('volume');

        foreach ($folders as $folder) {
            $leader = $byVolume->get((string) $folder->follows);

            if (! $leader instanceof self || isset($chosen[$folder->volume]) || ! isset($chosen[$leader->volume])) {
                continue;
            }

            $from = $leader->currentFolder();

            if ($chosen[$leader->volume] !== $from && str_starts_with($folder->currentFolder(), "{$from}/")) {
                $chosen[$folder->volume] = $chosen[$leader->volume].substr($folder->currentFolder(), strlen($from));
            }
        }

        return $chosen;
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
     * The names of the drop-ins Pods writes for this volume, and for its build.
     *
     * @return list<string>
     */
    public function dropInNames(): array
    {
        return [
            "{$this->volume}.volume.d/".self::DropIn,
            ...($this->build !== null ? ["{$this->build}.build.d/".self::DropIn] : []),
        ];
    }

    /**
     * The drop-ins of a Quadlet, in the order systemd reads them.
     *
     * @param  list<array{name: string, content: string}>  $files
     * @return list<array{name: string, content: string}>
     */
    protected static function dropInsOf(array $files, string $quadlet): array
    {
        $dropIns = array_values(array_filter(
            $files,
            fn (array $file): bool => str_starts_with($file['name'], "{$quadlet}.d/") && str_ends_with($file['name'], '.conf'),
        ));

        usort($dropIns, fn (array $a, array $b): int => strcmp(basename($a['name']), basename($b['name'])));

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
