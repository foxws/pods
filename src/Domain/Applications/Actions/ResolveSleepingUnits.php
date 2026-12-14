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
 * The units of an application's containers and pods that opted in to Sablier, with [X-Sablier]
 * Enable=true in their Quadlet or any of its drop-ins, whoever wrote them. A container's is the unit
 * its running container reports, or else the one Quadlet generates: ServiceName=, or the Quadlet's
 * name. A pod's is ServiceName=, or else the Quadlet's name with -pod, as Quadlet names it.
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

        $units = [
            ...$this->containerUnits($environment, $application, $files),
            ...array_map(fn (string $pod): string => self::service(UnitFile::effectiveValue($files, "{$pod}.pod", 'Pod', 'ServiceName') ?: "{$pod}-pod"), self::pods($files)),
        ];

        sort($units);

        return array_values(array_unique($units));
    }

    /**
     * The application's container Quadlets that sleep with Sablier, by name without .container, as
     * suspend names its containers too: the ones that opted in, and the ones in a pod that did, since
     * Sablier stops them with their pod.
     *
     * @param  list<QuadletFileData|array{name: string, content: string}>  $files
     * @return list<string>
     */
    public static function quadlets(array $files): array
    {
        $files = self::normalize($files);

        $containers = [...self::optedIn($files, 'container'), ...self::podContainers($files, self::pods($files))];

        sort($containers);

        return array_values(array_unique($containers));
    }

    /**
     * The application's pod Quadlets that opted in to Sablier, by name without .pod.
     *
     * @param  list<QuadletFileData|array{name: string, content: string}>  $files
     * @return list<string>
     */
    public static function pods(array $files): array
    {
        return self::optedIn(self::normalize($files), 'pod');
    }

    /**
     * The container Quadlets that run in one of the pods (Pod=NAME.pod), by name without .container.
     *
     * @param  list<QuadletFileData|array{name: string, content: string}>  $files
     * @param  list<string>  $pods  by name without .pod
     * @return list<string>
     */
    public static function podContainers(array $files, array $pods): array
    {
        $files = self::normalize($files);
        $pods = array_map(fn (string $pod): string => "{$pod}.pod", $pods);

        return array_values(array_map(
            fn (string $name): string => substr($name, 0, -strlen('.container')),
            array_filter(
                self::quadletNames($files, 'container'),
                fn (string $name): bool => in_array(UnitFile::effectiveValue($files, $name, 'Container', 'Pod'), $pods, true),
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
     * The units of the container Quadlets that opted in themselves.
     *
     * @param  list<array{name: string, content: string}>  $files
     * @return list<string>
     *
     * @throws LpodException
     */
    protected function containerUnits(Environment $environment, string $application, array $files): array
    {
        $quadlets = array_map(fn (string $name): string => "{$name}.container", self::optedIn($files, 'container'));

        if ($quadlets === []) {
            return [];
        }

        $containers = array_filter(
            $this->lpod->containers($environment),
            fn (HostContainerData $container): bool => $container->application === $application && $container->unit !== null,
        );

        return array_map(function (string $quadlet) use ($files, $containers): string {
            $running = array_find($containers, fn (HostContainerData $container): bool => $container->quadlet === $quadlet);

            return $running->unit ?? self::service(UnitFile::effectiveValue($files, $quadlet, 'Container', 'ServiceName') ?: substr($quadlet, 0, -strlen('.container')));
        }, $quadlets);
    }

    /**
     * The Quadlets of a type that opted in to Sablier, by name without the extension.
     *
     * @param  list<array{name: string, content: string}>  $files
     * @return list<string>
     */
    protected static function optedIn(array $files, string $type): array
    {
        return array_values(array_map(
            fn (string $name): string => substr($name, 0, -strlen(".{$type}")),
            array_filter(
                self::quadletNames($files, $type),
                fn (string $name): bool => self::isTrue(UnitFile::effectiveValue($files, $name, 'X-Sablier', 'Enable')),
            ),
        ));
    }

    /**
     * The Quadlets of a type among the files, drop-ins left out.
     *
     * @param  list<array{name: string, content: string}>  $files
     * @return list<string>
     */
    protected static function quadletNames(array $files, string $type): array
    {
        return array_values(array_filter(
            array_column($files, 'name'),
            fn (string $name): bool => ! str_contains($name, '/') && str_ends_with($name, ".{$type}"),
        ));
    }

    protected static function service(string $name): string
    {
        return str_ends_with($name, '.service') ? $name : "{$name}.service";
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
