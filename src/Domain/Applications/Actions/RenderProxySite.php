<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\RouteData;
use Domain\Applications\DataObjects\SablierData;
use Domain\Applications\DataObjects\SleepingUnitData;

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
 *
 * A route whose upstream is a unit that opted in to Sablier ([X-Sablier] Enable=true) goes through it
 * first, inside a route block so it runs before reverse_proxy: Sablier starts the unit and holds it for a
 * session. The units no route reaches, such as a worker, wake with the main route, so they still start on
 * a visit to the application. The main site shows Sablier's waiting page while they start, and the other
 * routes, such as APIs and WebSockets, hold the request instead, since a page would break them.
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
     * How long Sablier keeps an application's units running after its last request.
     */
    public const string SessionDuration = '30m';

    /**
     * How long a request other than the main site's waits for the units to start.
     */
    public const string BlockingTimeout = '1m';

    /**
     * @param  list<RouteData>  $routes  with their targets, as ApplicationRouteCollection::toRouteData() gives them
     * @param  list<SleepingUnitData>  $sleepers  the application's units that opted in to Sablier, which only go through it with a Sablier
     */
    public function __invoke(string $application, string $layout, array $routes, array $sleepers = [], ?SablierData $sablier = null): string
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

        $blocks = $this->withUnits($blocks, $sleepers);

        $rendered = $layout === self::HandlersLayout
            ? [$this->logger($application, ''), $this->skipped('pods-'.self::matcherName($application), ''), ...array_map(fn (array $block): string => $this->handler($application, $block, $sablier), $blocks)]
            : array_map(fn (array $block, int $index): string => $this->site($application, $block, $index === 0, $sablier), $blocks, array_keys($blocks));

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
     * Gives each block the sleeping units its target reaches, and the main block (or the first, without
     * one) also the ones no block reaches, which wake with a visit to the application, as all of them
     * did before routes woke only their own.
     *
     * @param  list<array{name: string, hosts: list<string>, target: string, main: bool}>  $blocks
     * @param  list<SleepingUnitData>  $sleepers
     * @return list<array{name: string, hosts: list<string>, target: string, main: bool, units: list<string>}>
     */
    protected function withUnits(array $blocks, array $sleepers): array
    {
        $unreached = array_filter($sleepers, fn (SleepingUnitData $sleeper): bool => array_find($blocks, fn (array $block): bool => $sleeper->isReachedBy($block['target'])) === null);
        $fallback = array_find_key($blocks, fn (array $block): bool => $block['main']) ?? 0;

        return array_map(function (array $block, int $index) use ($sleepers, $unreached, $fallback): array {
            $reached = array_filter($sleepers, fn (SleepingUnitData $sleeper): bool => $sleeper->isReachedBy($block['target']));
            $units = array_map(fn (SleepingUnitData $sleeper): string => $sleeper->unit, [...$reached, ...($index === $fallback ? $unreached : [])]);

            sort($units);

            return [...$block, 'units' => array_values(array_unique($units))];
        }, $blocks, array_keys($blocks));
    }

    /**
     * @param  array{name: string, hosts: list<string>, target: string, main: bool, units: list<string>}  $block
     */
    protected function site(string $application, array $block, bool $first, ?SablierData $sablier): string
    {
        $sites = implode(', ', array_map(fn (string $host): string => "{\$PROXY_SCHEME:https}://{$host}", $block['hosts']));

        return "{$sites} {\n"
            .($first ? $this->logger($application, "\t")."\n\n" : '')
            .$this->skipped('pods', "\t")."\n\n"
            .$this->visits($application, 'pods', "\t")
            .($block['main'] ? "\tencode zstd gzip\n" : '')
            .$this->proxy($block['target'], $this->sleep($application, $block['main'], $block['units'], $sablier))
            .'}';
    }

    /**
     * @param  array{name: string, hosts: list<string>, target: string, main: bool, units: list<string>}  $block
     */
    protected function handler(string $application, array $block, ?SablierData $sablier): string
    {
        return "@{$block['name']} host ".implode(' ', $block['hosts'])."\n"
            ."handle @{$block['name']} {\n"
            .$this->visits($application, 'pods-'.self::matcherName($application), "\t")
            .$this->proxy($block['target'], $this->sleep($application, $block['main'], $block['units'], $sablier))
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

    /**
     * Where a route sends its requests, through Sablier first when the application sleeps with it.
     *
     * @param  list<string>  $sleep  the lines of its sablier directive, or none
     */
    protected function proxy(string $target, array $sleep = []): string
    {
        $proxy = ["reverse_proxy {$target} {", "\tstream_close_delay 5m", '}'];

        $lines = $sleep === [] ? $proxy : ['route {', ...array_map(fn (string $line): string => "\t{$line}", [...$sleep, ...$proxy]), '}'];

        return implode('', array_map(fn (string $line): string => "\t{$line}\n", $lines));
    }

    /**
     * The sablier directive of a route of an application whose units opted in, or none: a waiting page
     * on the main site, and a request held until they run on the others.
     *
     * @param  list<string>  $units
     * @return list<string>
     */
    protected function sleep(string $application, bool $main, array $units, ?SablierData $sablier): array
    {
        if ($units === [] || $sablier === null) {
            return [];
        }

        $strategy = $main
            ? ['dynamic {', "\tdisplay_name ".self::matcherName($application), '}']
            : ['blocking {', "\ttimeout ".self::BlockingTimeout, '}'];

        return [
            "sablier {$sablier->url} {",
            "\tnames ".implode(',', $units),
            "\tsession_duration ".self::SessionDuration,
            ...array_map(fn (string $line): string => "\t{$line}", $strategy),
            '}',
        ];
    }
}
