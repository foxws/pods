<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ProxyRoutesData;
use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Applications\DataObjects\RouteData;
use Domain\Applications\DataObjects\SablierData;
use Domain\Applications\DataObjects\SleepingUnitData;
use Domain\Environments\Models\Environment;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * Gives the Pods proxy the routes of one or more applications, through lpod's generic commands only:
 *
 * 1. the routes lpod kept itself for the application, from Pods 1.x, are removed once (APP routes remove);
 * 2. a drop-in of the proxy joins the application's networks, so it reaches the containers by name
 *    (APP files write pods-proxy.container.d/pods-routes-APP.conf), or goes when there are no routes.
 *    Sablier's network has a drop-in of its own (pods-sablier.conf) while any application sleeps, since
 *    Podman refuses to start a container that names a network twice;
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

    /**
     * The proxy's drop-in for Sablier's network, shared by every application that sleeps. pods-routes-sablier.conf
     * would be the routes drop-in of an application named sablier, as the catalog's is.
     */
    public const string SablierDropIn = InstallProxy::Application.'.container.d/pods-sablier.conf';

    public function __construct(
        protected LpodClient $lpod,
        protected RenderProxySite $renderProxySite,
        protected ReloadProxy $reloadProxy,
        protected FindSablier $findSablier,
        protected ResolveSleepingUnits $resolveSleepingUnits,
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
        $sleepers = [];

        foreach ($routes as $application => $applicationRoutes) {
            $files[$application] = $applicationRoutes === [] ? [] : $this->filesOf($environment, (string) $application);
            $sleepers[$application] = $this->resolveSleepingUnits->sleepers($environment, (string) $application, $files[$application]);
        }

        $sablier = array_filter($sleepers) !== [] ? ($this->findSablier)($environment, $proxy, $withoutSablierOf) : null;
        $sleeping = $this->sleepingAfter($environment, $routes, $sleepers, $sablier);
        $restart = false;

        // While Sablier's own drop-in names its network, no routes drop-in may: Podman won't start a container that names one twice.
        $sablierNetworks = match (true) {
            $sleeping === [] => [],
            $sablier !== null => [$sablier->network],
            default => $this->sablierNetworks($environment),
        };

        foreach ($routes as $application => $applicationRoutes) {
            $networks = $applicationRoutes === [] ? [] : array_values(array_diff($this->networks($files[$application]), $sablierNetworks));

            $restart = $this->removeLpodRoutes($environment, (string) $application, $proxy) || $restart;
            $restart = $this->writeNetworks($environment, self::networksDropIn((string) $application), "{$application}'s containers", $networks) || $restart;
        }

        // Without a Sablier to look at, the drop-in stays as it is while applications it didn't deliver still sleep.
        if ($sleeping === []) {
            $restart = $this->writeNetworks($environment, self::SablierDropIn, 'Sablier', []) || $restart;
        } else {
            $restart = $this->dropSablierNetworks($environment, $sablierNetworks, array_map(strval(...), array_keys($routes))) || $restart;

            if ($sablier !== null) {
                $restart = $this->writeNetworks($environment, self::SablierDropIn, 'Sablier', [$sablier->network]) || $restart;
            }
        }

        if ($proxy->running && $restart) {
            $this->lpod->restartAndWait($environment, InstallProxy::Application);
        }

        $validate = $proxy->running && ($layout === null || $layout === $proxy->layout);
        $previous = $validate ? $this->readSites($environment, array_map(strval(...), array_keys($routes))) : null;
        $changed = false;

        foreach ($routes as $application => $applicationRoutes) {
            $changed = $this->writeSite($environment, (string) $application, $applicationRoutes, $layout ?? $proxy->layout, $sleepers[$application], $sablier, $previous) || $changed;
        }

        // Sites as they were need neither a check nor a reload: a restart above loaded them already.
        if ($validate && $changed) {
            $this->validate($environment, (array) $previous);
        }

        if ($reload && $proxy->running && ($changed || $previous === null)) {
            ($this->reloadProxy)($environment);
        }

        if ($sleeping !== ($environment->sleeping_applications ?? [])) {
            $environment->update(['sleeping_applications' => $sleeping]);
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
     * Which of the host's applications have their routes through Sablier once these are delivered: the ones
     * delivered now that opted in while a Sablier runs, and the ones remembered that weren't delivered. Pods
     * keeps them with their Quadlets that sleep, so lists can show them as sleeping without reading every
     * application's files.
     *
     * @param  array<string, list<RouteData>>  $routes
     * @param  array<string, list<SleepingUnitData>>  $sleepers
     * @return array<string, list<string>>
     */
    protected function sleepingAfter(Environment $environment, array $routes, array $sleepers, ?SablierData $sablier): array
    {
        $sleeping = [];

        foreach ($sleepers as $application => $applicationSleepers) {
            if ($sablier === null || $applicationSleepers === [] || $routes[$application] === []) {
                continue;
            }

            $quadlets = array_merge(...array_map(
                fn (SleepingUnitData $sleeper): array => [$sleeper->quadlet, ...array_map(fn (string $container): string => "{$container}.container", $sleeper->containers)],
                $applicationSleepers,
            ));

            $quadlets = array_values(array_unique($quadlets));
            sort($quadlets);

            $sleeping[(string) $application] = $quadlets;
        }

        $remembered = array_replace(array_diff_key($environment->sleeping_applications ?? [], $routes), $sleeping);
        ksort($remembered);

        return $remembered;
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
                && preg_match('#^'.preg_quote(InstallProxy::Application, '#').'\.container\.d/pods-(routes-.+|sablier)\.conf$#', $file->name) === 1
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
     * @param  string  $name  the drop-in, next to the proxy's Quadlet
     * @param  string  $reaches  what the networks let the proxy reach, for the drop-in's comment
     * @param  list<string>  $networks  the ones the proxy joins through it, none to remove it
     * @return bool whether the drop-in changed, which takes a restart of the proxy
     */
    protected function writeNetworks(Environment $environment, string $name, string $reaches, array $networks): bool
    {
        $current = array_find(
            $this->lpod->files($environment, InstallProxy::Application),
            fn (QuadletFileData $file): bool => $file->name === $name,
        )?->content;

        $wanted = $networks === [] ? null : implode("\n", [
            "# Written by Pods: lets the proxy reach {$reaches} by name.",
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
     * Takes Sablier's networks out of the routes drop-ins of applications this delivery leaves alone. Pods
     * before 2.9.2 named it in the drop-in of each application that slept, and only rewrote one when it
     * delivered that application's routes again, so a host that has one would refuse to start the proxy
     * once Sablier's own drop-in names the network too. A drop-in left without networks goes.
     *
     * @param  list<string>  $networks  the networks Sablier's own drop-in names
     * @param  list<string>  $delivered  the applications whose drop-ins this delivery wrote already
     * @return bool whether a drop-in changed
     *
     * @throws LpodException
     */
    protected function dropSablierNetworks(Environment $environment, array $networks, array $delivered): bool
    {
        if ($networks === []) {
            return false;
        }

        $skipped = array_map(self::networksDropIn(...), $delivered);
        $line = '/^Network=(?:'.implode('|', array_map(fn (string $network): string => preg_quote($network, '/'), $networks)).')\R?/m';
        $changed = false;

        foreach ($this->lpod->files($environment, InstallProxy::Application) as $file) {
            if (in_array($file->name, $skipped, true) || preg_match('#^'.preg_quote(InstallProxy::Application, '#').'\.container\.d/pods-routes-.+\.conf$#', $file->name) !== 1 || preg_match($line, $file->content) !== 1) {
                continue;
            }

            $content = (string) preg_replace($line, '', $file->content);

            if (preg_match('/^Network=/m', $content) === 1) {
                $this->lpod->writeFile($environment, InstallProxy::Application, $file->name, $content);
            } else {
                $this->lpod->removeFiles($environment, InstallProxy::Application, [$file->name]);
            }

            $changed = true;
        }

        return $changed;
    }

    /**
     * The networks Sablier's drop-in names now, for a delivery that leaves it as it is.
     *
     * @return list<string>
     *
     * @throws LpodException
     */
    protected function sablierNetworks(Environment $environment): array
    {
        $content = array_find(
            $this->lpod->files($environment, InstallProxy::Application),
            fn (QuadletFileData $file): bool => $file->name === self::SablierDropIn,
        )->content ?? '';

        preg_match_all('/^Network=(\S+)\s*$/m', $content, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * The application's own network Quadlets, such as hello.network, which its containers join.
     *
     * @param  list<array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>  $files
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
     * @return list<array{name: string, content: string, unit?: string|null, effective?: array<string, array<string, list<string>>>|null}>
     *
     * @throws LpodException
     */
    protected function filesOf(Environment $environment, string $application): array
    {
        return array_map(
            fn (QuadletFileData $file): array => $file->forUnitFile(),
            $this->lpod->files($environment, $application),
        );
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
     * @param  list<SleepingUnitData>  $sleepers  its units that opted in to Sablier
     * @param  array<string, string|null>|null  $previous  the site files as they were, when Pods read them
     * @return bool whether a file changed
     *
     * @throws LpodException
     */
    protected function writeSite(Environment $environment, string $application, array $routes, string $layout, array $sleepers, ?SablierData $sablier, ?array $previous): bool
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
        $content = ($this->renderProxySite)($application, $layout, $routes, $sleepers, $sablier);

        if ($previous !== null && ($previous[$file] ?? null) === $content && array_filter($others, fn (string $other): bool => ($previous[$other] ?? null) !== null) === []) {
            return false;
        }

        $this->lpod->writeMountedFile($environment, InstallProxy::Application, $file, $content);
        $this->lpod->removeMountedFiles($environment, InstallProxy::Application, $others);

        return true;
    }
}
