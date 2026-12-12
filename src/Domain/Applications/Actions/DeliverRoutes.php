<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ProxyRoutesData;
use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Applications\DataObjects\RouteData;
use Domain\Applications\DataObjects\SablierData;
use Domain\Containers\DataObjects\HostContainerData;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\Support\UnitFile;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * Gives the Pods proxy the routes of one or more applications, through lpod's generic commands only:
 *
 * 1. the routes lpod kept itself for the application, from Pods 1.x, are removed once (APP routes remove);
 * 2. a drop-in of the proxy joins the application's networks, so it reaches the containers by name
 *    (APP files write pods-proxy.container.d/pods-routes-APP.conf), or goes when there are no routes;
 * 3. a running proxy whose networks changed restarts, once for all of them;
 * 4. the site file goes into its sites folder (APP mount write, on the host, through the proxy's
 *    read-only /etc/caddy), in the layout of its Caddyfile, and the other layout's file goes;
 * 5. a running proxy checks its Caddyfile with the new sites (caddy validate in its container). When
 *    Caddy refuses them, the sites it had are put back, so its next start doesn't fail on them;
 * 6. a running proxy reloads once (ReloadProxy, caddy reload in its container), keeping open
 *    connections up. A stopped one reads the files when it starts, so it stays stopped.
 *
 * Sites written in another layout, before the Caddyfile changes to it, are checked with that Caddyfile
 * (ConfigureProxy), since the one the proxy has now doesn't import them.
 *
 * Without a proxy on the host there's nothing to deliver: Pods keeps the routes, and installing the proxy
 * delivers them all.
 */
class DeliverRoutes
{
    public const string SitesFolder = '/etc/caddy/sites';

    public function __construct(
        protected LpodClient $lpod,
        protected RenderProxySite $renderProxySite,
        protected ReloadProxy $reloadProxy,
        protected FindSablier $findSablier,
    ) {}

    /**
     * @param  array<string, list<RouteData>>  $routes  each application's, with their targets; none removes an application's
     * @param  string|null  $layout  the layout to write in, when the proxy's Caddyfile is about to change it
     * @param  bool  $reload  false when the caller restarts or reloads the proxy itself afterwards
     * @param  string|null  $withoutSablierOf  an application about to be removed, whose Sablier the routes no longer go through
     * @return bool whether there was a proxy to deliver them to
     *
     * @throws LpodException
     */
    public function __invoke(Environment $environment, array $routes, ?string $layout = null, bool $reload = true, ?string $withoutSablierOf = null): bool
    {
        $proxy = $this->lpod->proxyRoutes($environment);

        if (! $proxy->installed) {
            return false;
        }

        $files = [];
        $units = [];

        foreach ($routes as $application => $applicationRoutes) {
            $files[$application] = $applicationRoutes === [] ? [] : $this->filesOf($environment, (string) $application);
            $units[$application] = $this->sleepingUnits($environment, (string) $application, $files[$application]);
        }

        $sablier = array_filter($units) !== [] ? ($this->findSablier)($environment, $proxy, $withoutSablierOf) : null;
        $restart = false;

        foreach ($routes as $application => $applicationRoutes) {
            $networks = $applicationRoutes === [] ? [] : $this->networks($files[$application]);

            if ($sablier !== null && $units[$application] !== []) {
                $networks[] = $sablier->network;
            }

            $restart = $this->removeLpodRoutes($environment, (string) $application, $proxy) || $restart;
            $restart = $this->writeNetworks($environment, (string) $application, array_values(array_unique($networks))) || $restart;
        }

        if ($proxy->running && $restart) {
            $this->lpod->restartAndWait($environment, InstallProxy::Application);
        }

        $validate = $proxy->running && ($layout === null || $layout === $proxy->layout);
        $previous = $validate ? $this->readSites($environment, array_map(strval(...), array_keys($routes))) : null;
        $changed = false;

        foreach ($routes as $application => $applicationRoutes) {
            $changed = $this->writeSite($environment, (string) $application, $applicationRoutes, $layout ?? $proxy->layout, $units[$application], $sablier, $previous) || $changed;
        }

        // Sites as they were need neither a check nor a reload: a restart above loaded them already.
        if ($validate && $changed) {
            $this->validate($environment, (array) $previous);
        }

        if ($reload && $proxy->running && ($changed || $previous === null)) {
            ($this->reloadProxy)($environment);
        }

        return true;
    }

    /**
     * Gives the proxy every route Pods keeps for the host, such as once it's installed, or before its
     * Caddyfile changes layout.
     *
     * @throws LpodException
     */
    public function all(Environment $environment, ?string $layout = null, bool $reload = true, ?string $withoutSablierOf = null): bool
    {
        $routes = $environment->applicationRoutes()->ordered()->get()->toRouteDataByApplication();

        return $routes === [] ? false : $this($environment, $routes, $layout, $reload, $withoutSablierOf);
    }

    /**
     * Whether the routes drop-ins of other applications join one of the application's networks, so removing the
     * application, and its network Quadlets with it, would keep the proxy from starting.
     *
     * @throws LpodException
     */
    public function joinsNetworksOf(Environment $environment, string $application): bool
    {
        if ($application === InstallProxy::Application) {
            return false;
        }

        $networks = $this->networks($this->filesOf($environment, $application));

        if ($networks === []) {
            return false;
        }

        return array_any(
            $this->lpod->files($environment, InstallProxy::Application),
            fn (QuadletFileData $file): bool => $file->name !== self::networksDropIn($application)
                && preg_match('#^'.preg_quote(InstallProxy::Application, '#').'\.container\.d/pods-routes-.+\.conf$#', $file->name) === 1
                && array_any($networks, fn (string $network): bool => preg_match('/^Network='.preg_quote($network, '/').'$/m', $file->content) === 1),
        );
    }

    /**
     * The drop-in Pods writes for an application's networks, next to the proxy's Quadlet.
     */
    public static function networksDropIn(string $application): string
    {
        return InstallProxy::Application.".container.d/pods-routes-{$application}.conf";
    }

    /**
     * lpod's own site file and drop-in, which `lpod proxy routes` still lists, would route the same hostnames twice.
     *
     * @return bool whether the proxy's networks may have changed
     */
    protected function removeLpodRoutes(Environment $environment, string $application, ProxyRoutesData $proxy): bool
    {
        if ($proxy->of($application) === []) {
            return false;
        }

        $this->lpod->removeRoutes($environment, $application);

        return true;
    }

    /**
     * @param  list<string>  $networks  the ones the proxy joins for the application, none when it has no routes
     * @return bool whether the drop-in changed, which takes a restart of the proxy
     */
    protected function writeNetworks(Environment $environment, string $application, array $networks): bool
    {
        $name = self::networksDropIn($application);

        $current = array_find(
            $this->lpod->files($environment, InstallProxy::Application),
            fn (QuadletFileData $file): bool => $file->name === $name,
        )?->content;

        $wanted = $networks === [] ? null : implode("\n", [
            "# Written by Pods: lets the proxy reach {$application}'s containers by name.",
            '[Container]',
            ...array_map(fn (string $network): string => "Network={$network}", $networks),
        ])."\n";

        if ($current === $wanted) {
            return false;
        }

        if ($wanted === null) {
            $this->lpod->removeFiles($environment, InstallProxy::Application, [$name]);
        } else {
            $this->lpod->writeFile($environment, InstallProxy::Application, $name, $wanted);
        }

        return true;
    }

    /**
     * The application's own network Quadlets, such as hello.network, which its containers join.
     *
     * @param  list<array{name: string, content: string}>  $files
     * @return list<string>
     */
    protected function networks(array $files): array
    {
        $networks = array_values(array_map(
            fn (array $file): string => $file['name'],
            array_filter($files, fn (array $file): bool => ! str_contains($file['name'], '/') && str_ends_with($file['name'], '.network')),
        ));

        sort($networks);

        return $networks;
    }

    /**
     * The application's Quadlet files and drop-ins, as lpod reads them on the host.
     *
     * @return list<array{name: string, content: string}>
     *
     * @throws LpodException
     */
    protected function filesOf(Environment $environment, string $application): array
    {
        return array_map(
            fn (QuadletFileData $file): array => ['name' => $file->name, 'content' => $file->content],
            $this->lpod->files($environment, $application),
        );
    }

    /**
     * The units of the application's containers that opted in to Sablier, with [X-Sablier] Enable=true
     * in their Quadlet or any of its drop-ins, whoever wrote them. Each is the unit its running container
     * reports, or else the one Quadlet generates: ServiceName=, or the Quadlet's name.
     *
     * @param  list<array{name: string, content: string}>  $files
     * @return list<string>
     *
     * @throws LpodException
     */
    protected function sleepingUnits(Environment $environment, string $application, array $files): array
    {
        $quadlets = array_values(array_filter(
            array_column($files, 'name'),
            fn (string $name): bool => ! str_contains($name, '/') && str_ends_with($name, '.container')
                && in_array(strtolower((string) UnitFile::effectiveValue($files, $name, 'X-Sablier', 'Enable')), ['true', 'yes', 'on', '1'], true),
        ));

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
     * The site files of the applications, in both layouts, as they are before Pods writes them.
     *
     * @param  list<string>  $applications
     * @return array<string, string|null> each file's content, or null when there's none
     *
     * @throws LpodException
     */
    protected function readSites(Environment $environment, array $applications): array
    {
        $sites = [];

        foreach ($applications as $application) {
            foreach ($this->siteFiles($application) as $file) {
                $sites[$file] = $this->lpod->readMountedFile($environment, InstallProxy::Application, $file)?->content;
            }
        }

        return $sites;
    }

    /**
     * Checks the proxy's Caddyfile with the sites as they are now, and puts back the ones it had when
     * Caddy refuses it.
     *
     * @param  array<string, string|null>  $previous
     *
     * @throws LpodException
     */
    protected function validate(Environment $environment, array $previous): void
    {
        $validation = $this->lpod->exec($environment, InstallProxy::Container, ['caddy', 'validate', '--config', ConfigureProxy::Caddyfile, '--adapter', 'caddyfile'], timeout: 60);

        if ($validation->successful()) {
            return;
        }

        foreach ($previous as $file => $content) {
            if ($content !== null) {
                $this->lpod->writeMountedFile($environment, InstallProxy::Application, $file, $content);
            }
        }

        $missing = array_keys(array_filter($previous, fn (?string $content): bool => $content === null));

        if ($missing !== []) {
            $this->lpod->removeMountedFiles($environment, InstallProxy::Application, $missing);
        }

        throw LpodException::sitesInvalid($validation->plainStderr() ?: $validation->plainStdout());
    }

    /**
     * The application's site file in each layout.
     *
     * @return list<string>
     */
    protected function siteFiles(string $application): array
    {
        return array_map(
            fn (string $layout): string => self::SitesFolder.'/'.RenderProxySite::fileName($application, $layout),
            [RenderProxySite::SitesLayout, RenderProxySite::HandlersLayout],
        );
    }

    /**
     * Writes the application's site file, or removes it when it has no routes. The new file is written
     * first, through a file that replaces it, then the other layout's goes, so the routes are never gone.
     * When Pods read the files before (previous), it leaves ones that are already as they should be.
     *
     * @param  list<RouteData>  $routes
     * @param  list<string>  $units  its units that opted in to Sablier
     * @param  array<string, string|null>|null  $previous  the site files as they were, when Pods read them
     * @return bool whether a file changed
     *
     * @throws LpodException
     */
    protected function writeSite(Environment $environment, string $application, array $routes, string $layout, array $units, ?SablierData $sablier, ?array $previous): bool
    {
        $files = $this->siteFiles($application);

        if ($routes === []) {
            if ($previous !== null && array_filter(array_intersect_key($previous, array_flip($files)), fn (?string $content): bool => $content !== null) === []) {
                return false;
            }

            $this->lpod->removeMountedFiles($environment, InstallProxy::Application, $files);

            return true;
        }

        $file = self::SitesFolder.'/'.RenderProxySite::fileName($application, $layout);
        $others = array_values(array_diff($files, [$file]));
        $content = ($this->renderProxySite)($application, $layout, $routes, $units, $sablier);

        if ($previous !== null && ($previous[$file] ?? null) === $content && array_filter($others, fn (string $other): bool => ($previous[$other] ?? null) !== null) === []) {
            return false;
        }

        $this->lpod->writeMountedFile($environment, InstallProxy::Application, $file, $content);
        $this->lpod->removeMountedFiles($environment, InstallProxy::Application, $others);

        return true;
    }
}
