<?php

declare(strict_types=1);

namespace Modules\Web\Containers\Props;

use Domain\Applications\Actions\DescribeSleep;
use Domain\Applications\Actions\ResolveVisitsFile;
use Domain\Applications\Actions\SuggestSuspendSettings;
use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Applications\DataObjects\SleepingUnitData;
use Domain\Applications\DataObjects\SleepUnitData;
use Domain\Containers\DataObjects\ContainerSleepData;
use Domain\Containers\DataObjects\ContainerSuspendData;
use Domain\Environments\DataObjects\EnvironmentData;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\Support\UnitFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\ProvidesInertiaProperties;
use Inertia\RenderContext;
use Integrations\Lpod\LpodClient;
use Modules\Web\Environments\Concerns\ReadsFromHost;

/**
 * The props of a container's page: its inspection first, then its logs, Quadlet, drop-ins, sleep and suspend,
 * and its stats only when the page polls for them.
 */
class ContainerShowProps implements ProvidesInertiaProperties
{
    use ReadsFromHost;

    protected Environment $environment;

    protected string $container;

    /**
     * The files of the container's application, read once for both its Quadlet and its drop-ins.
     *
     * @var Collection<int, QuadletFileData>|null
     */
    protected ?Collection $applicationFiles = null;

    public function __construct(
        protected LpodClient $lpod,
        protected DescribeSleep $describeSleep,
        protected SuggestSuspendSettings $suggestSuspendSettings,
        protected ResolveVisitsFile $resolveVisitsFile,
    ) {}

    public function for(Environment $environment, string $container): self
    {
        $this->environment = $environment;
        $this->container = $container;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toInertiaProperties(RenderContext $context): array
    {
        return [
            'environment' => EnvironmentData::fromModel($this->environment),
            'name' => $this->container,
            'container' => $this->deferFromHost(fn () => $this->lpod->container($this->environment, $this->container), live: $this->changesTo($this->environment, "containers.{$this->container}")),
            'logs' => $this->deferFromHost(fn (): array => $this->lpod->containerLogs($this->environment, $this->container), 'details'),
            'stats' => $this->optionalFromHost(fn () => $this->lpod->containerStats($this->environment, $this->container)),
            'quadlet' => $this->deferFromHost(fn (): ?QuadletFileData => $this->quadlet(), 'details', live: $this->changesTo($this->environment, 'containers')),
            'dropIns' => $this->deferFromHost(fn (): array => $this->dropIns(), 'details', live: $this->changesTo($this->environment, 'containers')),
            'sleep' => $this->deferFromHost(fn (): ?ContainerSleepData => $this->sleep(), 'details', live: $this->changesTo($this->environment, 'containers', 'proxy.routes')),
            'suspend' => $this->deferFromHost(fn (): ?ContainerSuspendData => $this->suspend(), 'details', live: $this->changesTo($this->environment, 'containers')),
        ];
    }

    /**
     * The Quadlet file that defines the container, or null when it was started outside Quadlet.
     */
    protected function quadlet(): ?QuadletFileData
    {
        $quadlet = $this->lpod->container($this->environment, $this->container)->container->quadlet;

        if ($quadlet === null) {
            return null;
        }

        return $this->applicationFiles()->firstWhere('name', $quadlet);
    }

    /**
     * The drop-ins of the container's Quadlet (immich-server.container.d/memory.local.conf), in the
     * order Quadlet merges them, so the last one wins.
     *
     * @return list<QuadletFileData>
     */
    protected function dropIns(): array
    {
        $quadlet = $this->lpod->container($this->environment, $this->container)->container->quadlet;

        if ($quadlet === null) {
            return [];
        }

        return array_values($this->applicationFiles()
            ->filter(fn (QuadletFileData $file): bool => str_starts_with($file->name, "{$quadlet}.d/") && str_ends_with($file->name, '.conf'))
            ->sortBy(fn (QuadletFileData $file): string => basename($file->name), SORT_STRING)
            ->all());
    }

    /**
     * Whether the container sleeps with Sablier, or null when Quadlet doesn't run it. A container in a pod sleeps
     * with its pod, so that's the Quadlet to opt in. The proxy reaches it by its own name, or by its pod's.
     */
    protected function sleep(): ?ContainerSleepData
    {
        $container = $this->lpod->container($this->environment, $this->container)->container;

        if ($container->quadlet === null || $container->application === null) {
            return null;
        }

        $files = array_values($this->applicationFiles()->map(fn (QuadletFileData $file): array => ['name' => $file->name, 'content' => $file->content, 'unit' => $file->unit])->all());
        $pod = UnitFile::effectiveValue($files, $container->quadlet, 'Container', 'Pod');
        $quadlet = $pod !== null && str_ends_with($pod, '.pod') ? $pod : $container->quadlet;

        $sleep = ($this->describeSleep)($this->environment, $container->application, $files);
        $unit = array_find($sleep->units, fn (SleepUnitData $unit): bool => $unit->quadlet === $quadlet);

        $routes = $this->environment->applicationRoutes()->of($container->application)->ordered()->get()->toRouteData();
        $names = array_map(strtolower(...), array_filter([$container->name, $container->pod]));

        return new ContainerSleepData(
            application: $container->application,
            quadlet: $quadlet,
            unit: $unit,
            has_route: $unit->has_route ?? (new SleepingUnitData(unit: '', names: array_values($names)))->hasRoute($routes),
            sablier: $sleep->sablier,
        );
    }

    /**
     * Whether suspend pauses the container, or null when it can't: Quadlet doesn't run it, or it's its
     * application's main container or one another unit needs, which suspend never pauses.
     */
    protected function suspend(): ?ContainerSuspendData
    {
        $container = $this->lpod->container($this->environment, $this->container)->container;

        if ($container->quadlet === null || $container->application === null || ! str_ends_with($container->quadlet, '.container')) {
            return null;
        }

        $suggestion = ($this->suggestSuspendSettings)(
            $this->lpod->suspendContainers($this->environment, $container->application),
            array_values($this->applicationFiles()->all()),
            $this->environment->installations()->firstWhere('application', $container->application)?->manifest(),
            ($this->resolveVisitsFile)($this->environment, $container->application),
        );

        $name = Str::beforeLast($container->quadlet, '.container');

        if (! in_array($name, $suggestion->containers, true)) {
            return null;
        }

        return new ContainerSuspendData(
            application: $container->application,
            container: $name,
            suspend: $this->lpod->suspend($this->environment, $container->application),
            suggestion: $suggestion,
        );
    }

    /**
     * @return Collection<int, QuadletFileData>
     */
    protected function applicationFiles(): Collection
    {
        if ($this->applicationFiles !== null) {
            return $this->applicationFiles;
        }

        $application = $this->lpod->container($this->environment, $this->container)->container->application;

        return $this->applicationFiles = $application === null
            ? collect()
            : collect($this->lpod->files($this->environment, $application));
    }
}
