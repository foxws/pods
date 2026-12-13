<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Containers\DataObjects\HostContainerData;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\Support\UnitFile;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * The units of an application's containers that opted in to Sablier, with [X-Sablier] Enable=true in
 * their Quadlet or any of its drop-ins, whoever wrote them. Each is the unit its running container
 * reports, or else the one Quadlet generates: ServiceName=, or the Quadlet's name.
 */
class ResolveSleepingUnits
{
    public function __construct(
        protected LpodClient $lpod,
    ) {}

    /**
     * @param  list<QuadletFileData|array{name: string, content: string}>  $files  the application's, as lpod reads them on the host
     * @return list<string>
     *
     * @throws LpodException
     */
    public function __invoke(Environment $environment, string $application, array $files): array
    {
        $files = self::normalize($files);

        $quadlets = array_map(fn (string $name): string => "{$name}.container", self::quadlets($files));

        if ($quadlets === []) {
            return [];
        }

        $containers = array_filter(
            $this->lpod->containers($environment),
            fn (HostContainerData $container): bool => $container->application === $application && $container->unit !== null,
        );

        $units = array_map(function (string $quadlet) use ($files, $containers): string {
            $running = array_find($containers, fn (HostContainerData $container): bool => $container->quadlet === $quadlet);
            $service = UnitFile::effectiveValue($files, $quadlet, 'Container', 'ServiceName') ?: substr($quadlet, 0, -strlen('.container'));

            return $running->unit ?? (str_ends_with($service, '.service') ? $service : "{$service}.service");
        }, $quadlets);

        sort($units);

        return array_values(array_unique($units));
    }

    /**
     * The application's container Quadlets that opted in to Sablier, by name without .container, as
     * suspend names its containers too.
     *
     * @param  list<QuadletFileData|array{name: string, content: string}>  $files
     * @return list<string>
     */
    public static function quadlets(array $files): array
    {
        $files = self::normalize($files);

        return array_values(array_map(
            fn (string $name): string => substr($name, 0, -strlen('.container')),
            array_filter(
                array_column($files, 'name'),
                fn (string $name): bool => ! str_contains($name, '/') && str_ends_with($name, '.container') && self::enabled($files, $name),
            ),
        ));
    }

    /**
     * Whether a drop-in's content opts its Quadlet in to Sablier, as systemd reads a boolean.
     */
    public static function optsIn(string $content): bool
    {
        return self::isTrue(UnitFile::value($content, 'X-Sablier', 'Enable'));
    }

    /**
     * @param  list<array{name: string, content: string}>  $files
     */
    protected static function enabled(array $files, string $quadlet): bool
    {
        return self::isTrue(UnitFile::effectiveValue($files, $quadlet, 'X-Sablier', 'Enable'));
    }

    /**
     * @param  list<QuadletFileData|array{name: string, content: string}>  $files
     * @return list<array{name: string, content: string}>
     */
    protected static function normalize(array $files): array
    {
        return array_map(
            fn (QuadletFileData|array $file): array => $file instanceof QuadletFileData ? ['name' => $file->name, 'content' => $file->content] : $file,
            $files,
        );
    }

    protected static function isTrue(?string $value): bool
    {
        return in_array(strtolower((string) $value), ['true', 'yes', 'on', '1'], true);
    }
}
