<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Applications\DataObjects\SleepingUnitData;
use Domain\Containers\DataObjects\HostContainerData;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\Support\UnitFile;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * The units of an application's containers and pods that opted in to Sablier, with [X-Sablier]
 * Enable=true in their Quadlet or any of its drop-ins, whoever wrote them. Each is the unit lpod's
 * APP files gives the Quadlet (lpod 4.11.0): the one Quadlet generates, with ServiceName= from its
 * drop-ins, such as NAME.service or NAME-pod.service. A Quadlet without one, which Podman can't
 * read, has no unit to wake, so it's left out.
 */
class ResolveSleepingUnits
{
    public function __construct(
        protected LpodClient $lpod,
    ) {}

    /**
     * @param  list<QuadletFileData|array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>  $files  the application's, as lpod reads them on the host
     * @return list<string>
     *
     * @throws LpodException
     */
    public function __invoke(Environment $environment, string $application, array $files): array
    {
        $units = array_map(fn (SleepingUnitData $sleeper): string => $sleeper->unit, $this->sleepers($environment, $application, $files));

        sort($units);

        return array_values(array_unique($units));
    }

    /**
     * The units that opted in, each with the names the proxy reaches it by, so a route only wakes the ones
     * its upstream names: a container's ContainerName= (or the name Quadlet gives it, systemd-NAME) and its
     * running container's, and a pod's PodName= (or systemd-NAME) and its containers' names.
     *
     * @param  list<QuadletFileData|array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>  $files  the application's, as lpod reads them on the host
     * @return list<SleepingUnitData>
     *
     * @throws LpodException
     */
    public function sleepers(Environment $environment, string $application, array $files): array
    {
        $files = self::normalize($files);

        $pods = array_filter(self::pods($files), fn (string $pod): bool => self::unit($files, "{$pod}.pod") !== null);

        return [
            ...$this->containerSleepers($environment, $application, $files),
            ...array_values(array_map(function (string $pod) use ($files): SleepingUnitData {
                $containers = self::podContainers($files, [$pod]);

                return new SleepingUnitData(
                    unit: (string) self::unit($files, "{$pod}.pod"),
                    names: self::names([
                        UnitFile::effectiveValue($files, "{$pod}.pod", 'Pod', 'PodName') ?: "systemd-{$pod}",
                        ...array_map(fn (string $container): string => self::containerName($files, $container), $containers),
                    ]),
                    quadlet: "{$pod}.pod",
                    containers: $containers,
                    opted_in_by: self::optedInBy($files, "{$pod}.pod"),
                );
            }, $pods)),
        ];
    }

    /**
     * The application's container Quadlets that sleep with Sablier, by name without .container, as
     * suspend names its containers too: the ones that opted in, and the ones in a pod that did, since
     * Sablier stops them with their pod.
     *
     * @param  list<QuadletFileData|array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>  $files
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
     * @param  list<QuadletFileData|array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>  $files
     * @return list<string>
     */
    public static function pods(array $files): array
    {
        return self::optedIn(self::normalize($files), 'pod');
    }

    /**
     * The container Quadlets that run in one of the pods (Pod=NAME.pod), by name without .container.
     *
     * @param  list<QuadletFileData|array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>  $files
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
     * The container Quadlets that opted in themselves, with their units and names.
     *
     * @param  list<array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>  $files
     * @return list<SleepingUnitData>
     *
     * @throws LpodException
     */
    protected function containerSleepers(Environment $environment, string $application, array $files): array
    {
        $names = array_values(array_filter(
            self::optedIn($files, 'container'),
            fn (string $name): bool => self::unit($files, "{$name}.container") !== null,
        ));

        if ($names === []) {
            return [];
        }

        $containers = array_filter(
            $this->lpod->containers($environment),
            fn (HostContainerData $container): bool => $container->application === $application && $container->id !== null,
        );

        return array_map(function (string $name) use ($files, $containers): SleepingUnitData {
            $quadlet = "{$name}.container";
            $running = array_find($containers, fn (HostContainerData $container): bool => $container->quadlet === $quadlet);

            return new SleepingUnitData(
                unit: (string) self::unit($files, $quadlet),
                names: self::names([self::containerName($files, $name), $running?->name]),
                quadlet: $quadlet,
                containers: [$name],
                opted_in_by: self::optedInBy($files, $quadlet),
            );
        }, $names);
    }

    /**
     * The unit lpod gives a Quadlet among the files, or null when it gives none.
     *
     * @param  list<array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>  $files
     */
    protected static function unit(array $files, string $quadlet): ?string
    {
        $file = array_find($files, fn (array $file): bool => $file['name'] === $quadlet);

        return ($file['unit'] ?? null) ?: null;
    }

    /**
     * The files that opt a Quadlet in to Sablier: itself, or its drop-ins, in the order systemd reads them.
     *
     * @param  list<array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>  $files
     * @return list<string>
     */
    protected static function optedInBy(array $files, string $quadlet): array
    {
        $sources = [['name' => $quadlet, 'content' => (string) UnitFile::content($files, $quadlet)], ...UnitFile::dropInsOf($files, $quadlet)];

        return array_values(array_map(
            fn (array $file): string => $file['name'],
            array_filter($sources, fn (array $file): bool => self::optsIn($file['content'])),
        ));
    }

    /**
     * The name Podman gives a container Quadlet's container: ContainerName=, or systemd-NAME.
     *
     * @param  list<array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>  $files
     */
    protected static function containerName(array $files, string $container): string
    {
        return UnitFile::effectiveValue($files, "{$container}.container", 'Container', 'ContainerName') ?: "systemd-{$container}";
    }

    /**
     * @param  list<string|null>  $names
     * @return list<string>
     */
    protected static function names(array $names): array
    {
        return array_values(array_unique(array_map(strtolower(...), array_filter($names, fn (?string $name): bool => $name !== null && $name !== ''))));
    }

    /**
     * The Quadlets of a type that opted in to Sablier, by name without the extension.
     *
     * @param  list<array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>  $files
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
     * @param  list<array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>  $files
     * @return list<string>
     */
    protected static function quadletNames(array $files, string $type): array
    {
        return array_values(array_filter(
            array_column($files, 'name'),
            fn (string $name): bool => ! str_contains($name, '/') && str_ends_with($name, ".{$type}"),
        ));
    }

    /**
     * @param  list<QuadletFileData|array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>  $files
     * @return list<array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>
     */
    protected static function normalize(array $files): array
    {
        return array_map(
            fn (QuadletFileData|array $file): array => $file instanceof QuadletFileData ? $file->forUnitFile() : $file,
            $files,
        );
    }

    protected static function isTrue(?string $value): bool
    {
        return in_array(strtolower((string) $value), ['true', 'yes', 'on', '1'], true);
    }
}
