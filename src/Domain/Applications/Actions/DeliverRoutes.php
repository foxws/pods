<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ProxyRoutesData;
use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Applications\DataObjects\RouteData;
use Domain\Environments\Models\Environment;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * Gives the Pods proxy the routes of one or more applications, through lpod's generic commands only:
 *
 * 1. the routes lpod kept itself for the application, from Pods 1.x, are removed once (APP routes remove);
 * 2. a drop-in of the proxy joins the application's networks, so it reaches the containers by name
 *    (APP files write pods-proxy.container.d/pods-routes-APP.conf), or goes when there are no routes;
 * 3. a proxy that's stopped starts, and one whose networks changed restarts, once for all of them and
 *    before anything is written into it, so the write never meets a container that's restarting;
 * 4. the site file goes into its sites folder (container exec), in the layout of its Caddyfile;
 * 5. Caddy reloads once (APP reload, the proxy Quadlet's ReloadCmd=), keeping open connections up.
 *
 * Without a proxy on the host there's nothing to deliver: Pods keeps the routes, and installing the proxy
 * delivers them all.
 */
class DeliverRoutes
{
    public const string SitesFolder = '/etc/caddy/sites';

    /**
     * Writes the site file given as $2 from stdin, or removes the application's ($1) when $2 is "none".
     * The new file is written next to it first, so Caddy never reads half a file.
     */
    protected const string WriteSite = <<<'SH'
        set -e
        mkdir -p /etc/caddy/sites
        cd /etc/caddy/sites
        if [ "$2" = none ]; then rm -f -- "$1.caddy" "$1.Caddyfile"; exit 0; fi
        cat > ".$2.pods"
        rm -f -- "$1.caddy" "$1.Caddyfile"
        mv -f -- ".$2.pods" "$2"
        SH;

    public function __construct(
        protected LpodClient $lpod,
        protected RenderProxySite $renderProxySite,
    ) {}

    /**
     * @param  array<string, list<RouteData>>  $routes  each application's, with their targets; none removes an application's
     * @param  string|null  $layout  the layout to write in, when the proxy's Caddyfile is about to change it
     * @param  bool  $reload  false when the caller restarts or reloads the proxy itself afterwards
     * @return bool whether there was a proxy to deliver them to
     *
     * @throws LpodException
     */
    public function __invoke(Environment $environment, array $routes, ?string $layout = null, bool $reload = true): bool
    {
        $proxy = $this->lpod->proxyRoutes($environment);

        if (! $proxy->installed) {
            return false;
        }

        $restart = false;

        foreach ($routes as $application => $applicationRoutes) {
            $restart = $this->removeLpodRoutes($environment, (string) $application, $proxy) || $restart;
            $restart = $this->writeNetworks($environment, (string) $application, $applicationRoutes) || $restart;
        }

        if (! $proxy->running) {
            $this->lpod->startAndWait($environment, InstallProxy::Application);
        } elseif ($restart) {
            $this->lpod->restartAndWait($environment, InstallProxy::Application);
        }

        foreach ($routes as $application => $applicationRoutes) {
            $this->writeSite($environment, (string) $application, $applicationRoutes, $layout ?? $proxy->layout);
        }

        if ($reload) {
            $this->lpod->reload($environment, InstallProxy::Application);
        }

        return true;
    }

    /**
     * Gives the proxy every route Pods keeps for the host, such as once it's installed, or before its
     * Caddyfile changes layout.
     *
     * @throws LpodException
     */
    public function all(Environment $environment, ?string $layout = null, bool $reload = true): bool
    {
        $routes = $environment->applicationRoutes()->ordered()->get()->toRouteDataByApplication();

        return $routes === [] ? false : $this($environment, $routes, $layout, $reload);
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
     * @param  list<RouteData>  $routes
     * @return bool whether the drop-in changed, which takes a restart of the proxy
     */
    protected function writeNetworks(Environment $environment, string $application, array $routes): bool
    {
        $name = self::networksDropIn($application);
        $networks = $routes === [] ? [] : $this->networks($environment, $application);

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
     * @return list<string>
     */
    protected function networks(Environment $environment, string $application): array
    {
        $networks = array_values(array_map(
            fn (QuadletFileData $file): string => $file->name,
            array_filter(
                $this->lpod->files($environment, $application),
                fn (QuadletFileData $file): bool => ! str_contains($file->name, '/') && str_ends_with($file->name, '.network'),
            ),
        ));

        sort($networks);

        return $networks;
    }

    /**
     * @param  list<RouteData>  $routes
     *
     * @throws LpodException
     */
    protected function writeSite(Environment $environment, string $application, array $routes, string $layout): void
    {
        $file = $routes === [] ? 'none' : RenderProxySite::fileName($application, $layout);

        $result = $this->lpod->exec(
            $environment,
            InstallProxy::Container,
            ['sh', '-c', self::WriteSite, 'sh', $application, $file],
            input: $routes === [] ? null : ($this->renderProxySite)($application, $layout, $routes),
            timeout: 60,
        );

        if (! $result->successful()) {
            throw LpodException::siteNotWritten($file === 'none' ? RenderProxySite::fileName($application, $layout) : $file, $result->stderr);
        }
    }
}
