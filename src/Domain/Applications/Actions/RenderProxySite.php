<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\RouteData;

/**
 * The Caddy config of an application's routes, as Pods delivers it to the proxy's sites folder. The
 * main route and the routes via it share one site or matcher, and each other route gets its own. In
 * the "sites" layout every hostname is a site of its own; in the "handlers" layout they're matchers
 * inside the proxy's wildcard site. Every reverse_proxy keeps WebSockets open for 5 minutes after a
 * reload, since every change of routes reloads Caddy. It's what lpod wrote before Pods did.
 */
class RenderProxySite
{
    public const string SitesLayout = 'sites';

    public const string HandlersLayout = 'handlers';

    /**
     * @param  list<RouteData>  $routes  with their targets, as ApplicationRouteCollection::toRouteData() gives them
     */
    public function __invoke(string $application, string $layout, array $routes): string
    {
        $grouped = array_values(array_filter($routes, fn (RouteData $route): bool => $route->main || $route->via === 'main'));
        $rest = array_values(array_filter($routes, fn (RouteData $route): bool => ! $route->main && $route->via !== 'main'));

        $blocks = [];

        if ($grouped !== []) {
            $blocks[] = $this->block($application, array_map(fn (RouteData $route): string => $route->host, $grouped), $grouped[0]->target, true, $layout);
        }

        foreach ($rest as $route) {
            $blocks[] = $this->block("{$application}-{$route->role}", [$route->host], $route->target, false, $layout);
        }

        return implode("\n", [
            "# Written by Pods from the routes of {$application}. Pods replaces this file when they change.",
            ...$blocks,
        ])."\n";
    }

    /**
     * The file the application's routes go in, in the proxy's sites folder.
     */
    public static function fileName(string $application, string $layout): string
    {
        return $layout === self::HandlersLayout ? "{$application}.caddy" : "{$application}.Caddyfile";
    }

    /**
     * @param  list<string>  $hosts
     */
    protected function block(string $name, array $hosts, string $target, bool $main, string $layout): string
    {
        $proxy = "\treverse_proxy {$target} {\n\t\tstream_close_delay 5m\n\t}\n";

        if ($layout === self::HandlersLayout) {
            return "\n@{$name} host ".implode(' ', $hosts)."\nhandle @{$name} {\n{$proxy}}";
        }

        $sites = implode(', ', array_map(fn (string $host): string => "{\$PROXY_SCHEME:https}://{$host}", $hosts));

        return "\n{$sites} {\n".($main ? "\tencode zstd gzip\n" : '')."{$proxy}}";
    }
}
