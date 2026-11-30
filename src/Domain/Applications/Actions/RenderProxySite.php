<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\RouteData;

/**
 * The Caddy config of an application's routes, as Pods delivers it to the proxy's sites folder. The
 * main route and the routes via it share one site or matcher, and each other route gets its own. In
 * the "sites" layout every hostname is a site of its own; in the "handlers" layout they're matchers
 * inside the proxy's wildcard site. Every reverse_proxy keeps WebSockets open for 5 minutes after a
 * reload, since every change of routes reloads Caddy.
 *
 * Every visit through any of the routes goes to the application's visits file, which suspend watches
 * to wake what it paused: a logger of its own (no_hostname, so only log_name reaches it), with nothing
 * of the request in it but the time, and rolled at 1 MB. Health checks and uptime monitors are left
 * out (log_skip), so they don't keep an application awake.
 */
class RenderProxySite
{
    public const string SitesLayout = 'sites';

    public const string HandlersLayout = 'handlers';

    /**
     * Where the proxy's container sees the visits folder, which its drop-in mounts.
     */
    public const string VisitsFolder = '/var/log/pods-visits';

    /**
     * Paths of health checks, such as Laravel's /up.
     */
    public const array HealthPaths = ['/up', '/health', '/healthz', '/livez', '/readyz', '/ping'];

    /**
     * User agents of uptime monitors and probes, case-insensitive.
     */
    public const string MonitorAgents = '(?i)(uptime-kuma|uptimerobot|betteruptime|pingdom|statuscake|ohdear|gatus|healthchecks\.io|kube-probe|blackbox-exporter)';

    /**
     * @param  list<RouteData>  $routes  with their targets, as ApplicationRouteCollection::toRouteData() gives them
     */
    public function __invoke(string $application, string $layout, array $routes): string
    {
        $grouped = array_values(array_filter($routes, fn (RouteData $route): bool => $route->main || $route->via === 'main'));
        $rest = array_values(array_filter($routes, fn (RouteData $route): bool => ! $route->main && $route->via !== 'main'));

        $blocks = [];

        if ($grouped !== []) {
            $blocks[] = ['name' => $application, 'hosts' => array_map(fn (RouteData $route): string => $route->host, $grouped), 'target' => $grouped[0]->target, 'main' => true];
        }

        foreach ($rest as $route) {
            $blocks[] = ['name' => "{$application}-{$route->role}", 'hosts' => [$route->host], 'target' => $route->target, 'main' => false];
        }

        $rendered = $layout === self::HandlersLayout
            ? [$this->logger($application, ''), $this->skipped('pods-'.self::matcherName($application), ''), ...array_map(fn (array $block): string => $this->handler($application, $block), $blocks)]
            : array_map(fn (array $block, int $index): string => $this->site($application, $block, $index === 0), $blocks, array_keys($blocks));

        return implode("\n", [
            "# Written by Pods from the routes of {$application}. Pods replaces this file when they change.",
            ...array_map(fn (string $part): string => "\n{$part}", $rendered),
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
     * The name of the application's visits logger.
     */
    public static function loggerName(string $application): string
    {
        return 'pods-visits-'.self::matcherName($application);
    }

    /**
     * The application's name as Caddy takes it in logger and matcher names.
     */
    protected static function matcherName(string $application): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $application);
    }

    /**
     * @param  array{name: string, hosts: list<string>, target: string, main: bool}  $block
     */
    protected function site(string $application, array $block, bool $first): string
    {
        $sites = implode(', ', array_map(fn (string $host): string => "{\$PROXY_SCHEME:https}://{$host}", $block['hosts']));

        return "{$sites} {\n"
            .($first ? $this->logger($application, "\t")."\n\n" : '')
            .$this->skipped('pods', "\t")."\n\n"
            .$this->visits($application, 'pods', "\t")
            .($block['main'] ? "\tencode zstd gzip\n" : '')
            .$this->proxy($block['target'])
            .'}';
    }

    /**
     * @param  array{name: string, hosts: list<string>, target: string, main: bool}  $block
     */
    protected function handler(string $application, array $block): string
    {
        return "@{$block['name']} host ".implode(' ', $block['hosts'])."\n"
            ."handle @{$block['name']} {\n"
            .$this->visits($application, 'pods-'.self::matcherName($application), "\t")
            .$this->proxy($block['target'])
            .'}';
    }

    /**
     * The application's visits logger, which only the routes that name it write to.
     */
    protected function logger(string $application, string $indent): string
    {
        $file = self::VisitsFolder.'/'.ResolveVisitsFile::fileName($application);

        return implode("\n", array_map(fn (string $line): string => $indent.$line, [
            'log '.self::loggerName($application).' {',
            "\toutput file {$file} {",
            "\t\troll_size 1mb",
            "\t\troll_keep 1",
            "\t}",
            "\tformat filter {",
            "\t\trequest delete",
            "\t\tresp_headers delete",
            "\t}",
            "\tno_hostname",
            '}',
        ]));
    }

    /**
     * The matchers of the requests that aren't visits: health checks and uptime monitors.
     */
    protected function skipped(string $prefix, string $indent): string
    {
        return "{$indent}@{$prefix}-health path ".implode(' ', self::HealthPaths)."\n"
            ."{$indent}@{$prefix}-monitor header_regexp User-Agent ".self::MonitorAgents;
    }

    /**
     * Sends a route's requests to the visits logger, but for the health checks and monitors.
     */
    protected function visits(string $application, string $prefix, string $indent): string
    {
        return "{$indent}log_name ".self::loggerName($application)."\n"
            ."{$indent}log_skip @{$prefix}-health\n"
            ."{$indent}log_skip @{$prefix}-monitor\n";
    }

    protected function proxy(string $target): string
    {
        return "\treverse_proxy {$target} {\n\t\tstream_close_delay 5m\n\t}\n";
    }
}
