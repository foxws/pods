<?php

declare(strict_types=1);

namespace Domain\Quadlets\Support;

use Domain\Quadlets\Enums\QuadletType;

/**
 * Reads keys from Quadlet files and their drop-ins as systemd does, for files about to be
 * installed or read from the host.
 */
class UnitFile
{
    /**
     * The last value of a key in a section of a unit file, as systemd reads it.
     */
    public static function value(string $content, string $section, string $key): ?string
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

    /**
     * Whether a file is a drop-in next to a Quadlet, as lpod names it: hello.container.d/memory.conf.
     */
    public static function isDropIn(string $name): bool
    {
        return preg_match('#^[^/]+\.('.QuadletType::pattern().')\.d/[^/]+\.conf$#', $name) === 1;
    }

    /**
     * The Quadlet a drop-in belongs to: hello.container for hello.container.d/memory.conf.
     */
    public static function quadletOf(string $dropIn): string
    {
        return substr($dropIn, 0, (int) strrpos($dropIn, '.d/'));
    }

    /**
     * The files that aren't drop-ins, which podman quadlet install and check take.
     *
     * @param  list<array{name: string, content: string}>  $files
     * @return list<array{name: string, content: string}>
     */
    public static function withoutDropIns(array $files): array
    {
        return array_values(array_filter($files, fn (array $file): bool => ! self::isDropIn($file['name'])));
    }

    /**
     * The drop-ins among the files, which lpod writes next to their installed Quadlets.
     *
     * @param  list<array{name: string, content: string}>  $files
     * @return list<array{name: string, content: string}>
     */
    public static function dropIns(array $files): array
    {
        return array_values(array_filter($files, fn (array $file): bool => self::isDropIn($file['name'])));
    }

    /**
     * The last value of a key in a Quadlet, with its drop-ins read after it.
     *
     * @param  list<array{name: string, content: string}>  $files
     */
    public static function effectiveValue(array $files, string $quadlet, string $section, string $key): ?string
    {
        $value = self::value((string) self::content($files, $quadlet), $section, $key);

        foreach (self::dropInsOf($files, $quadlet) as $dropIn) {
            $value = self::value($dropIn['content'], $section, $key) ?? $value;
        }

        return $value;
    }

    /**
     * The drop-ins of a Quadlet, in the order systemd reads them.
     *
     * @param  list<array{name: string, content: string}>  $files
     * @return list<array{name: string, content: string}>
     */
    public static function dropInsOf(array $files, string $quadlet): array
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
    public static function content(array $files, string $name): ?string
    {
        foreach ($files as $file) {
            if ($file['name'] === $name) {
                return $file['content'];
            }
        }

        return null;
    }
}
