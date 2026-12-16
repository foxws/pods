<?php

declare(strict_types=1);

use Domain\Environments\Models\Environment;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Integrations\Ssh\Contracts\RunsHostCommands;
use Integrations\Ssh\Testing\FakeHostRunner;
use Tests\CreatesApplication;

expect()
    ->extend('toBeSameModel', fn (Model $model) => $this->is($model)->toBeTrue());

uses(TestCase::class, CreatesApplication::class, RefreshDatabase::class)
    ->beforeEach(function () {
        // Make sure we do not run on production
        throw_if(app()->environment() === 'production');

        // Fake instances
        Bus::fake();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Storage::fake();

        // Keep SSH keys and known_hosts files out of the real storage directory
        $sshDirectory = sys_get_temp_dir().'/pods-ssh-'.Str::random(16);
        config([
            'services.pods.ssh_directory' => $sshDirectory,
            'services.pods.ssh_control_directory' => "{$sshDirectory}/control",
        ]);

        // Setup database
        $this->seed();
    })
    ->afterEach(function () {
        File::deleteDirectory((string) config('services.pods.ssh_directory'));
    })
    ->in(__DIR__);

/**
 * Runs the jobs of a class that the faked bus took, as the queue worker would.
 *
 * @param  class-string  $job
 */
function runDispatched(string $job): void
{
    Bus::dispatched($job)->each(fn (object $dispatched) => app()->call([$dispatched, 'handle']));
}

/**
 * Sends broadcasts to a broadcaster that always throws, as an unreachable Reverb would, and lets
 * them through the faked bus, which they go through, so a test sees whether a failed broadcast
 * fails what sent it.
 */
function broadcastToFailingBroadcaster(): void
{
    Broadcast::extend('failing', fn (): Broadcaster => new class extends Broadcaster
    {
        public function auth($request): mixed
        {
            return null;
        }

        public function validAuthenticationResponse($request, $result): mixed
        {
            return null;
        }

        public function broadcast(array $channels, $event, array $payload = []): void
        {
            throw new BroadcastException('Reverb is down.');
        }
    });

    config(['broadcasting.connections.failing' => ['driver' => 'failing'], 'broadcasting.default' => 'failing']);
    Broadcast::forgetDrivers();

    Bus::getFacadeRoot()->except(BroadcastEvent::class);
}

/**
 * Binds a fake host that answers lpod commands with the contract fixtures.
 */
function fakeLpod(): FakeHostRunner
{
    $fixture = lpodFixture(...);

    $runner = new FakeHostRunner([
        'version --json' => $fixture('version'),
        'self-update * --json' => $fixture('version'),
        'host --json' => $fixture('host'),
        'apps --json' => appsWithProxy(),
        'secrets --json' => $fixture('secrets'),
        // Before "* status --json", which would match "APP suspend status --json" too.
        '* suspend status --json' => $fixture('suspend-status'),
        '* suspend enable --stdin --json' => $fixture('ok'),
        '* suspend disable --json' => $fixture('ok'),
        '* suspend containers --json' => $fixture('suspend-containers'),
        '* ondemand disable --json' => $fixture('ok'),
        '* status --json' => $fixture('app-status'),
        '* files --json' => $fixture('app-files'),
        '* files remove *' => $fixture('app-files-remove'),
        '* files write *' => $fixture('app-files-write'),
        '* logs --json *' => $fixture('app-logs'),
        '* up --no-block --json' => $fixture('ok'),
        '* down --no-block --json' => $fixture('ok'),
        '* down --force --json' => $fixture('ok'),
        '* restart --no-block --json' => $fixture('ok'),
        '* redeploy --no-block --json' => $fixture('ok'),
        '* up --json' => $fixture('ok'),
        '* restart --json' => $fixture('ok'),
        'secret create *' => $fixture('ok'),
        '* secret add *' => $fixture('ok'),
        'secret rm *' => $fixture('ok'),
        // Before "* remove*--json", which would match "APP mount remove" too.
        '* mount read * --json' => $fixture('app-mount-read'),
        '* mount write * --stdin --json' => $fixture('app-mount-write'),
        '* mount rename * --json' => $fixture('ok'),
        '* mount remove * --json' => $fixture('app-mount-remove'),
        '* remove*--json' => $fixture('ok'),
        'containers --json*' => $fixture('containers'),
        'container * inspect --json' => $fixture('container-inspect'),
        'container * logs --json *' => $fixture('app-logs'),
        'container * start --json' => $fixture('ok'),
        'container * stop --json' => $fixture('ok'),
        'container * restart --json' => $fixture('ok'),
        'container * stats --json' => $fixture('container-stats'),
        // What Pods writes into the proxy's container prints nothing, unless it keeps a backup.
        'container systemd-pods-proxy exec *' => json_encode(['contract' => 1, 'exit_code' => 0, 'stdout' => '', 'stderr' => '']),
        'container * exec *' => $fixture('container-exec'),
        'containers prune --json' => $fixture('container-prune'),
        'pods --json*' => $fixture('pods'),
        'events --json *' => $fixture('events'),
        'images --json' => $fixture('images'),
        'image pull * --json' => $fixture('ok'),
        'image rm * --json' => $fixture('ok'),
        'images prune --json' => $fixture('image-prune'),
        'auto-update --dry-run --json' => $fixture('ok'),
        'volumes sizes --json' => $fixture('volume-sizes'),
        'volumes --json' => $fixture('volumes'),
        'volume rm * --json' => $fixture('ok'),
        // Not JSON: the archive streams into a file.
        'volume export *' => 'tar archive of the volume',
        'volumes prune --json' => $fixture('volume-prune'),
        'networks --json' => $fixture('networks'),
        'network rm * --json' => $fixture('ok'),
        'networks prune --json' => $fixture('network-prune'),
        'journal --json *' => $fixture('journal'),
        'quadlet check --stdin --json' => $fixture('quadlet-check'),
        'quadlet install *' => $fixture('ok'),
        'quadlet fetch *' => $fixture('quadlet-fetch'),
        'quadlet catalog *' => $fixture('quadlet-catalog'),
        'quadlet tags *' => $fixture('quadlet-tags'),
        'quadlet head *' => $fixture('quadlet-head'),
        'quadlet changes *' => $fixture('quadlet-changes'),
        'proxy routes --json' => $fixture('proxy-routes'),
        'proxy settings --json' => proxySettingsOfMode('local'),
        '* timers --json' => $fixture('app-timers'),
        '* timers set --stdin --json' => $fixture('ok'),
        '* timers run * --json' => $fixture('ok'),
        'settings --json' => $fixture('host-settings'),
        'settings set *' => $fixture('ok'),
    ]);

    app()->instance(RunsHostCommands::class, $runner);

    return $runner;
}

/**
 * Gives the JSON of an lpod contract fixture.
 */
function lpodFixture(string $name): string
{
    return file_get_contents(__DIR__."/Fixtures/lpod/contract-1/{$name}.json");
}

/**
 * Gives the JSON of lpod APP suspend containers for these container names and the units that need each.
 *
 * @param  array<string, list<string>>  $containers
 */
function lpodSuspendContainers(array $containers): string
{
    return json_encode(['contract' => 1, 'containers' => array_map(fn (string $name, array $neededBy): array => [
        'name' => $name,
        'unit' => "{$name}.service",
        'needed_by' => $neededBy,
    ], array_keys($containers), $containers)]);
}

/**
 * Gives the JSON of lpod APP files for these file names and contents. Each Quadlet gets the unit
 * Quadlet names it by default (NAME.service, NAME-pod.service, NAME-volume.service, …), unless
 * $units gives another, as for ServiceName=; drop-ins and other files get none. A Quadlet in
 * $effective gets those directives, as lpod merges them; the others get none, so Pods merges them.
 *
 * @param  array<string, string>  $files
 * @param  array<string, string|null>  $units  by file name
 * @param  array<string, array<string, array<string, list<string>>>>  $effective  by file name
 */
function lpodFiles(array $files, array $units = [], array $effective = []): string
{
    $unit = function (string $name) use ($units): ?string {
        if (array_key_exists($name, $units)) {
            return $units[$name];
        }

        if (str_contains($name, '/') || preg_match('/^(.+)\.(container|kube|pod|volume|network|image|build)$/', $name, $match) !== 1) {
            return null;
        }

        return in_array($match[2], ['container', 'kube'], true) ? "{$match[1]}.service" : "{$match[1]}-{$match[2]}.service";
    };

    return json_encode(['contract' => 1, 'files' => array_map(fn (string $name, string $content): array => [
        'name' => $name,
        'path' => "/home/blue/.config/containers/systemd/immich/{$name}",
        'content' => $content,
        'unit' => $unit($name),
        'effective' => $effective[$name] ?? null,
    ], array_keys($files), $files)]);
}

/**
 * The names and contents of the files in the app-files fixture.
 *
 * @return array<string, string>
 */
function lpodFixtureFiles(): array
{
    return array_column(json_decode(lpodFixture('app-files'), true)['files'], 'content', 'name');
}

/**
 * The routes Pods keeps for an application, in order, in the shape RouteData::forLpod() gives them.
 *
 * @return list<array{role: string, host: string, upstream: string, main: bool, via: ?string}>
 */
function routesKeptFor(Environment $environment, string $application): array
{
    return $environment->applicationRoutes()->of($application)->ordered()->get()->map->only(['role', 'host', 'upstream', 'main', 'via'])->values()->all();
}

/**
 * The site file Pods last wrote into the proxy's sites folder for an application, and what it wrote,
 * with lpod's "pods-proxy mount write", or "none" when it last removed both of its files.
 *
 * @return array{file: string, content: ?string}|null
 */
function siteWrittenFor(FakeHostRunner $lpod, string $application): ?array
{
    $sites = ["/etc/caddy/sites/{$application}.Caddyfile", "/etc/caddy/sites/{$application}.caddy"];

    $call = collect($lpod->recorded())->last(fn (array $call): bool => ($call['arguments'][1] ?? null) === 'mount'
        && (($call['arguments'][2] === 'write' && in_array($call['arguments'][3], $sites, true))
            || ($call['arguments'][2] === 'remove' && array_diff($sites, $call['arguments']) === [])));

    if ($call === null) {
        return null;
    }

    return $call['arguments'][2] === 'write'
        ? ['file' => basename($call['arguments'][3]), 'content' => $call['input']]
        : ['file' => 'none', 'content' => null];
}

/**
 * Where lpod first wrote the file at path inside the proxy's container, with "pods-proxy mount write".
 */
function mountWriteAt(FakeHostRunner $lpod, string $path): int|false
{
    return collect($lpod->recorded())->pluck('arguments')->search(fn (array $arguments): bool => $arguments === ['pods-proxy', 'mount', 'write', $path, '--stdin', '--json']);
}

/**
 * Has caddy reload in the proxy's container fail with the error, as it does for a site Caddy refuses.
 */
function failProxyReload(FakeHostRunner $lpod, string $error = 'Error: caddy reload failed'): FakeHostRunner
{
    return $lpod->respond('container systemd-pods-proxy exec --json -- caddy reload *', json_encode([
        'contract' => 1, 'exit_code' => 1, 'stdout' => '', 'stderr' => $error,
    ]));
}

/**
 * The files of a proxy from Pods 1.x, as lpod pods-proxy files prints them: no drop-in of Pods, and not
 * lpod's lpod-proxy.conf either, which is in the top-level pods-proxy.container.d folder lpod doesn't list.
 */
function proxyFilesFromPods1(): string
{
    return lpodFiles([
        'pods-proxy.container' => "[Container]\nImage=docker.io/library/caddy:2\n",
    ]);
}

/**
 * What "lpod apps --json" prints with the Pods proxy among the applications, in status, or without
 * it when status is null.
 */
function appsWithProxy(?string $status = 'running'): string
{
    $payload = json_decode(lpodFixture('apps'), true);

    if ($status !== null) {
        $payload['applications'][] = [
            'name' => 'pods-proxy',
            'unit' => 'pods-proxy.service',
            'kind' => 'container',
            'status' => $status,
            'pods' => 0,
            'containers' => $status === 'running' ? 1 : 0,
            'ports' => [],
            'labels' => [],
        ];
    }

    return json_encode($payload);
}

/**
 * What "lpod proxy settings --json" prints for a proxy in mode, which Pods imports once: the
 * fixture's wildcard site under home.example.com, or the fixture without its domain, DNS provider
 * and resolvers in another mode, so its routes are a site per hostname.
 */
function proxySettingsOfMode(string $mode): string
{
    $payload = json_decode(lpodFixture('proxy-settings'), true);

    if ($mode !== 'wildcard') {
        $payload['settings'] = [...$payload['settings'], 'mode' => $mode, 'domain' => null, 'dns_provider' => null, 'resolvers' => null, 'dns_token' => false];
    }

    return json_encode($payload);
}

/**
 * What "lpod proxy routes --json" says with no routes of lpod's own.
 */
function proxyWithoutLpodRoutes(): string
{
    return json_encode(['contract' => 1, 'proxy' => ['installed' => true, 'running' => true, 'layout' => 'sites', 'domain' => null], 'routes' => []]);
}

/**
 * A fake host whose Pods proxy is in status (null when it isn't installed), with the settings of
 * mode for Pods to import, and no routes of lpod's own.
 */
function proxyOnHost(FakeHostRunner $lpod, ?string $status = 'running', string $mode = 'local'): FakeHostRunner
{
    return $lpod
        ->respond('apps --json', appsWithProxy($status))
        ->respond('proxy settings --json', proxySettingsOfMode($mode))
        ->respond('proxy routes --json', proxyWithoutLpodRoutes());
}
