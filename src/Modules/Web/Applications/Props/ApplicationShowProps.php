<?php

declare(strict_types=1);

namespace Modules\Web\Applications\Props;

use Domain\Applications\Actions\DescribeSleep;
use Domain\Applications\Actions\ImportRoutes;
use Domain\Applications\Actions\InstallProxy;
use Domain\Applications\Actions\ListApplicationUpdates;
use Domain\Applications\Actions\ListReachableUpstreams;
use Domain\Applications\Actions\ReadProxy;
use Domain\Applications\Actions\ResolveVisitsFile;
use Domain\Applications\Actions\SuggestRoutes;
use Domain\Applications\Actions\SuggestSuspendSettings;
use Domain\Applications\Actions\SyncInstallation;
use Domain\Applications\DataObjects\ApplicationSleepData;
use Domain\Applications\DataObjects\InstallationData;
use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Applications\DataObjects\ReachableUpstreamData;
use Domain\Applications\DataObjects\RouteData;
use Domain\Applications\DataObjects\TimerData;
use Domain\Applications\Enums\UpstreamReach;
use Domain\Applications\Models\Installation;
use Domain\Environments\DataObjects\EnvironmentData;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\DataObjects\VolumeFolderData;
use Domain\Shared\Events\ActivityChanged;
use Domain\Users\DataObjects\PinData;
use Domain\Users\Enums\PinType;
use Domain\Users\Models\User;
use Domain\Volumes\Actions\ListApplicationVolumes;
use Domain\Volumes\DataObjects\HostVolumeData;
use Domain\Volumes\DataObjects\VolumeExportData;
use Inertia\Inertia;
use Inertia\ProvidesInertiaProperties;
use Inertia\RenderContext;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;
use Modules\Web\Environments\Concerns\ReadsFromHost;

/**
 * The props of an application's page. Most are read from the host after the page renders,
 * in groups that load in parallel: the status first, then the details (with the timers), the routes and the updates.
 */
class ApplicationShowProps implements ProvidesInertiaProperties
{
    use ReadsFromHost;

    protected Environment $environment;

    protected string $application;

    /**
     * @var list<QuadletFileData>|null
     */
    protected ?array $files = null;

    protected Installation|false|null $installation = null;

    public function __construct(
        protected LpodClient $lpod,
        protected SuggestSuspendSettings $suggestSuspendSettings,
        protected ResolveVisitsFile $resolveVisitsFile,
        protected SyncInstallation $syncInstallation,
        protected ListApplicationUpdates $listApplicationUpdates,
        protected SuggestRoutes $suggestRoutes,
        protected ListReachableUpstreams $listReachableUpstreams,
        protected ImportRoutes $importRoutes,
        protected DescribeSleep $describeSleep,
        protected ReadProxy $readProxy,
        protected ListApplicationVolumes $listApplicationVolumes,
    ) {}

    public function for(Environment $environment, string $application): self
    {
        $this->environment = $environment;
        $this->application = $application;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toInertiaProperties(RenderContext $context): array
    {
        return [
            'environment' => EnvironmentData::fromModel($this->environment),
            'name' => $this->application,
            'pinned' => $this->pin($context),
            'upstreamReaches' => UpstreamReach::options(),
            'application' => $this->deferFromHost(fn () => $this->lpod->application($this->environment, $this->application), live: $this->changesTo($this->environment, $this->key())),
            'suspend' => $this->deferFromHost(fn () => $this->lpod->suspend($this->environment, $this->application), live: $this->changesTo($this->environment, $this->key('suspend'))),
            'suspendSuggestion' => $this->deferFromHost(fn () => ($this->suggestSuspendSettings)(
                $this->lpod->suspendContainers($this->environment, $this->application),
                $this->files(),
                $this->installation()?->manifest(),
                ($this->resolveVisitsFile)($this->environment, $this->application),
            ), 'details'),
            'files' => $this->deferFromHost(fn (): array => $this->files(), 'details', live: $this->changesTo($this->environment, $this->key())),
            'sleep' => $this->deferFromHost(fn (): ApplicationSleepData => $this->sleep(), 'details', live: $this->changesTo($this->environment, $this->key(), 'containers', 'proxy.routes')),
            'installation' => $this->deferFromHost(fn (): ?InstallationData => $this->installationData(), 'details', live: $this->changesTo($this->environment, $this->key())),
            'routes' => $this->deferFromHost(fn () => ($this->suggestRoutes)(
                $this->application,
                ($this->readProxy)($this->environment),
                $this->routes(),
                $this->installation()?->manifest(),
                $this->reachable(),
            ), 'routes', live: $this->changesTo($this->environment, 'apps.'.InstallProxy::Application, 'proxy.routes', 'containers', 'networks')),
            'timers' => $this->deferFromHost(fn (): array => $this->timers(), 'details', live: $this->changesTo($this->environment, $this->key('timers'))),
            'folders' => $this->deferFromHost(fn (): array => $this->folders(), 'details', live: $this->changesTo($this->environment, $this->key())),
            'updates' => $this->deferFromHost(fn (): array => $this->installation() !== null ? ($this->listApplicationUpdates)($this->installation()) : [], 'updates'),
            'logs' => $this->deferFromHost(fn (): array => $this->lpod->logs($this->environment, $this->application), 'details'),
            'secrets' => $this->deferFromHost(fn (): array => $this->lpod->secrets($this->environment), 'details', live: $this->changesTo($this->environment, 'secrets')),
            // Only for the Volumes tab, which asks for them when it opens: the sizes walk every file.
            'volumes' => $this->optionalFromHost(fn (): array => ($this->listApplicationVolumes)($this->environment, $this->application), live: $this->changesTo($this->environment, 'volumes')),
            'sizes' => $this->optionalFromHost(fn (): array => $this->lpod->volumeSizes($this->environment)),
            'exports' => Inertia::optional(fn (): array => $this->exports())->live(
                on: ActivityChanged::class,
                channel: ActivityChanged::environmentChannel($this->environment),
            ),
        ];
    }

    /**
     * The `LpodClient` cache key of the application's status, or of a part of it (`suspend`, `timers`).
     * Every write to its files forgets the status too, so the files and the installation reload on it.
     */
    protected function key(?string $part = null): string
    {
        return $part === null ? "apps.{$this->application}" : "apps.{$this->application}.{$part}";
    }

    /**
     * The current user's pin of the application, if they pinned it.
     */
    protected function pin(RenderContext $context): ?PinData
    {
        /** @var User $user */
        $user = $context->request->user();

        $pin = $user->pins()->ofType(PinType::Application)->on($this->environment)->firstWhere('name', $this->application);

        return $pin !== null ? PinData::fromModel($pin) : null;
    }

    /**
     * How the application sleeps with Sablier, from the files it read for the details.
     */
    protected function sleep(): ApplicationSleepData
    {
        return ($this->describeSleep)($this->environment, $this->application, $this->files());
    }

    /**
     * The application's files, read once for the details that need them.
     *
     * @return list<QuadletFileData>
     */
    protected function files(): array
    {
        return $this->files ??= $this->lpod->files($this->environment, $this->application);
    }

    /**
     * The installation Pods keeps of the application, if it installed it.
     */
    protected function installation(): ?Installation
    {
        if ($this->installation === null) {
            $this->installation = $this->environment->installations()->firstWhere('application', $this->application) ?? false;
        }

        return $this->installation ?: null;
    }

    /**
     * The application's timers. Pods sets them up from its pods.yml, so only an application whose
     * stored pods.yml names timers asks the host, which keeps the page working on a host whose
     * lpod has no timers command.
     *
     * @return list<TimerData>
     */
    protected function timers(): array
    {
        if (($this->installation()?->manifest()->timers ?? []) === []) {
            return [];
        }

        return $this->lpod->timers($this->environment, $this->application);
    }

    /**
     * The folders of the bind volumes its stored pods.yml asks for, which the page can move. Only an
     * application whose pods.yml names volumes reads its files for them.
     *
     * @return list<VolumeFolderData>
     */
    protected function folders(): array
    {
        $manifest = $this->installation()?->manifest();

        if ($manifest === null || $manifest->volumes === []) {
            return [];
        }

        return VolumeFolderData::fromFiles($manifest, array_map(
            fn (QuadletFileData $file): array => ['name' => $file->name, 'content' => $file->content],
            $this->files(),
        ));
    }

    /**
     * The routes Pods keeps for the application, after taking the host's in once.
     *
     * @return list<RouteData>
     */
    protected function routes(): array
    {
        $this->importRoutes->once($this->environment);

        return $this->environment->applicationRoutes()->of($this->application)->ordered()->get()->toRouteData();
    }

    /**
     * Where the proxy can reach the application's containers. The routes still show when the host
     * can't list its containers or networks, without these.
     *
     * @return list<ReachableUpstreamData>
     */
    protected function reachable(): array
    {
        try {
            return ($this->listReachableUpstreams)(
                $this->application,
                $this->lpod->containers($this->environment),
                $this->lpod->networks($this->environment),
            );
        } catch (LpodException $exception) {
            report($exception);

            return [];
        }
    }

    /**
     * The newest exports of the application's volumes, from the database. None while the host
     * can't list its volumes, since Pods only knows which are the application's from there.
     *
     * @return list<VolumeExportData>
     */
    protected function exports(): array
    {
        try {
            $volumes = array_map(fn (HostVolumeData $volume): string => $volume->name, ($this->listApplicationVolumes)($this->environment, $this->application));
        } catch (LpodException $exception) {
            report($exception);

            return [];
        }

        return array_values(VolumeExportData::collect($this->environment->volumeExports()->ofVolumes($volumes)->latest('id')->limit(25)->get())->all());
    }

    /**
     * The installation, compared with the files on the host first.
     */
    protected function installationData(): ?InstallationData
    {
        $installation = $this->installation();

        return $installation !== null ? InstallationData::fromModel(($this->syncInstallation)($installation, $this->files())) : null;
    }
}
