<?php

declare(strict_types=1);

namespace Domain\Quadlets\Support;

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
