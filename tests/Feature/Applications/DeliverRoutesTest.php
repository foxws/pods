<?php

declare(strict_types=1);

use Domain\Applications\Enums\ApplicationTaskStatus;
use Domain\Applications\Jobs\RemoveApplication;
use Domain\Applications\Models\ApplicationRoute;
use Domain\Applications\Models\ApplicationTask;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
use Illuminate\Support\Facades\Cache;
use Integrations\Ssh\HostResult;
use Integrations\Ssh\Testing\FakeHostRunner;
use Modules\Web\Applications\Controllers\ApplicationController;
use Modules\Web\Applications\Controllers\ApplicationRoutesController;
use Modules\Web\Environments\Controllers\EnvironmentProxyController;

beforeEach(function () {
    $this->owner = User::factory()->create()->assignRole('super-admin');
    $this->environment = Environment::factory()->create(['routes_imported_at' => now()]);
});

/**
 * The Quadlet files of an application with a network, as "lpod APP files --json" prints them.
 */
function filesWithNetwork(string $application): string
{
    $file = fn (string $name, string $content): array => ['name' => $name, 'path' => "/home/blue/.config/containers/systemd/{$application}/{$name}", 'content' => $content];

    return json_encode(['contract' => 1, 'files' => [
        $file("{$application}.container", "[Container]\nNetwork={$application}.network\n"),
        $file("{$application}.network", "[Network]\n"),
    ]]);
}

/**
 * The proxy's own files, with the networks drop-in Pods wrote for hello.
 */
function proxyFilesWithDropIn(string $dropIn): string
{
    return json_encode(['contract' => 1, 'files' => [
        ['name' => 'pods-proxy.container', 'path' => '/home/blue/.config/containers/systemd/pods-proxy/pods-proxy.container', 'content' => "[Container]\n"],
        ['name' => 'pods-proxy.container.d/pods-routes-hello.conf', 'path' => '/home/blue/.config/containers/systemd/pods-proxy/pods-proxy.container.d/pods-routes-hello.conf', 'content' => $dropIn],
    ]]);
}

function helloDropIn(): string
{
    return "# Written by Pods: lets the proxy reach hello's containers by name.\n[Container]\nNetwork=hello.network\n";
}

/**
 * Where each command first ran, by a part of its arguments.
 */
function ranAt(FakeHostRunner $lpod, Closure $matches): int|false
{
    return collect($lpod->recorded())->pluck('arguments')->search($matches);
}

function saveHelloRoutes(mixed $test, array $routes): mixed
{
    return $test->actingAs($test->owner)
        ->put(action([ApplicationRoutesController::class, 'update'], [$test->environment, 'hello']), ['routes' => $routes]);
}

$helloRoutes = [
    ['role' => 'app', 'host' => 'hello.home.arpa', 'upstream' => 'systemd-hello:8000'],
    ['role' => 's3', 'host' => 's3.hello.home.arpa', 'upstream' => 'systemd-hello-rustfs:9000', 'via' => 'main'],
    ['role' => 'mail', 'host' => 'mail.hello.home.arpa', 'upstream' => 'systemd-hello-mailpit:8025'],
];

it('writes a site per hostname into the proxy, the ones via the main route sharing its site', function () use ($helloRoutes) {
    $lpod = fakeLpod()->respond('proxy routes --json', proxyWithoutLpodRoutes());

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    expect(siteWrittenFor($lpod, 'hello'))->toBe(['file' => 'hello.Caddyfile', 'content' => <<<'CADDY'
        # Written by Pods from the routes of hello. Pods replaces this file when they change.

        {$PROXY_SCHEME:https}://hello.home.arpa, {$PROXY_SCHEME:https}://s3.hello.home.arpa {
        	log pods-visits-hello {
        		output file /var/log/pods-visits/hello.log {
        			roll_size 1mb
        			roll_keep 1
        		}
        		format filter {
        			request delete
        			resp_headers delete
        		}
        		no_hostname
        	}

        	@pods-health path /up /health /healthz /livez /readyz /ping
        	@pods-monitor header_regexp User-Agent (?i)(uptime-kuma|uptimerobot|betteruptime|pingdom|statuscake|ohdear|gatus|healthchecks\.io|kube-probe|blackbox-exporter)

        	log_name pods-visits-hello
        	log_skip @pods-health
        	log_skip @pods-monitor
        	encode zstd gzip
        	reverse_proxy systemd-hello:8000 {
        		stream_close_delay 5m
        	}
        }

        {$PROXY_SCHEME:https}://mail.hello.home.arpa {
        	@pods-health path /up /health /healthz /livez /readyz /ping
        	@pods-monitor header_regexp User-Agent (?i)(uptime-kuma|uptimerobot|betteruptime|pingdom|statuscake|ohdear|gatus|healthchecks\.io|kube-probe|blackbox-exporter)

        	log_name pods-visits-hello
        	log_skip @pods-health
        	log_skip @pods-monitor
        	reverse_proxy systemd-hello-mailpit:8025 {
        		stream_close_delay 5m
        	}
        }

        CADDY]);
    $lpod->assertRan(['container', 'systemd-pods-proxy', 'exec', '--json', '--', 'caddy', 'reload', '--config', '/etc/caddy/Caddyfile']);
});

it('writes matchers inside the wildcard site of a proxy in the handlers layout', function () use ($helloRoutes) {
    $lpod = fakeLpod()->respond('proxy routes --json', proxyWithoutLpodRoutes(['layout' => 'handlers', 'domain' => 'home.example.com']));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    expect(siteWrittenFor($lpod, 'hello'))->toBe(['file' => 'hello.caddy', 'content' => <<<'CADDY'
        # Written by Pods from the routes of hello. Pods replaces this file when they change.

        log pods-visits-hello {
        	output file /var/log/pods-visits/hello.log {
        		roll_size 1mb
        		roll_keep 1
        	}
        	format filter {
        		request delete
        		resp_headers delete
        	}
        	no_hostname
        }

        @pods-hello-health path /up /health /healthz /livez /readyz /ping
        @pods-hello-monitor header_regexp User-Agent (?i)(uptime-kuma|uptimerobot|betteruptime|pingdom|statuscake|ohdear|gatus|healthchecks\.io|kube-probe|blackbox-exporter)

        @hello host hello.home.arpa s3.hello.home.arpa
        handle @hello {
        	log_name pods-visits-hello
        	log_skip @pods-hello-health
        	log_skip @pods-hello-monitor
        	reverse_proxy systemd-hello:8000 {
        		stream_close_delay 5m
        	}
        }

        @hello-mail host mail.hello.home.arpa
        handle @hello-mail {
        	log_name pods-visits-hello
        	log_skip @pods-hello-health
        	log_skip @pods-hello-monitor
        	reverse_proxy systemd-hello-mailpit:8025 {
        		stream_close_delay 5m
        	}
        }

        CADDY]);
});

it('joins the application\'s networks, and restarts the proxy before writing into it', function () use ($helloRoutes) {
    $lpod = fakeLpod()
        ->respond('proxy routes --json', proxyWithoutLpodRoutes())
        ->respond('hello files --json', filesWithNetwork('hello'));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    $write = ranAt($lpod, fn (array $arguments): bool => $arguments === ['pods-proxy', 'files', 'write', 'pods-proxy.container.d/pods-routes-hello.conf', '--stdin', '--json']);
    $restart = ranAt($lpod, fn (array $arguments): bool => $arguments === ['pods-proxy', 'restart', '--json']);
    $site = mountWriteAt($lpod, '/etc/caddy/sites/hello.Caddyfile');

    $lpod->assertRan(fn (array $arguments, ?string $input): bool => $arguments[1] === 'files' && $arguments[2] === 'write' && $input === helloDropIn());
    expect($write)->toBeInt()
        ->and($restart)->toBeGreaterThan($write)
        ->and($site)->toBeGreaterThan($restart);
});

it('neither writes the networks again nor restarts the proxy when they are the same', function () use ($helloRoutes) {
    $lpod = fakeLpod()
        ->respond('proxy routes --json', proxyWithoutLpodRoutes())
        ->respond('hello files --json', filesWithNetwork('hello'))
        ->respond('pods-proxy files --json', proxyFilesWithDropIn(helloDropIn()));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    expect(collect($lpod->recorded())->pluck('arguments')->map(fn (array $arguments): string => implode(' ', $arguments)))
        ->not->toContain('pods-proxy files write pods-proxy.container.d/pods-routes-hello.conf --stdin --json')
        ->not->toContain('pods-proxy restart --json');
});

it('takes an application\'s site and networks off the proxy when it has no routes', function () {
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'hello']);
    $lpod = fakeLpod()
        ->respond('proxy routes --json', proxyWithoutLpodRoutes())
        ->respond('pods-proxy files --json', proxyFilesWithDropIn(helloDropIn()));

    saveHelloRoutes($this, [])->assertInertiaFlash('type', 'success');

    $lpod->assertRan(['pods-proxy', 'files', 'remove', 'pods-proxy.container.d/pods-routes-hello.conf', '--json']);
    expect(siteWrittenFor($lpod, 'hello'))->toBe(['file' => 'none', 'content' => null]);
});

it('writes the sites of a stopped proxy without starting or reloading it, since it reads them when it starts', function () use ($helloRoutes) {
    $lpod = fakeLpod()
        ->respond('proxy routes --json', proxyWithoutLpodRoutes(['running' => false]))
        ->respond('hello files --json', filesWithNetwork('hello'));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    expect(siteWrittenFor($lpod, 'hello')['file'])->toBe('hello.Caddyfile')
        ->and(collect($lpod->recorded())->pluck('arguments'))
        ->not->toContain(['pods-proxy', 'up', '--json'])
        ->not->toContain(['pods-proxy', 'restart', '--json'])
        ->not->toContain(['container', 'systemd-pods-proxy', 'exec', '--json', '--', 'caddy', 'reload', '--config', '/etc/caddy/Caddyfile']);
});

it('removes the routes lpod kept itself for the application first', function () use ($helloRoutes) {
    $lpod = fakeLpod();

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    expect(ranAt($lpod, fn (array $arguments): bool => $arguments === ['hello', 'routes', 'remove', '--json']))
        ->toBeLessThan(ranAt($lpod, fn (array $arguments): bool => $arguments === ['pods-proxy', 'restart', '--json']));
    expect(collect($lpod->recorded())->pluck('arguments'))->not->toContain(['hello', 'routes', 'set', '--stdin', '--json']);
});

it('only keeps the routes while the host has no proxy', function () use ($helloRoutes) {
    $lpod = fakeLpod()->respond('proxy routes --json', proxyWithoutLpodRoutes(['installed' => false, 'running' => false]));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    expect(siteWrittenFor($lpod, 'hello'))->toBeNull()
        ->and(routesKeptFor($this->environment, 'hello'))->toHaveCount(3);
});

it('keeps the old routes when lpod cannot write the site', function () use ($helloRoutes) {
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'hello', 'host' => 'old.home.arpa']);
    fakeLpod()
        ->respond('proxy routes --json', proxyWithoutLpodRoutes())
        ->respond('pods-proxy mount write *', new HostResult(1, '', '/etc/caddy/sites/hello.Caddyfile goes through a symlink on the host, which lpod leaves alone.'));

    saveHelloRoutes($this, $helloRoutes)
        ->assertInertiaFlash('type', 'error')
        ->assertInertiaFlash('description', 'lpod pods-proxy mount write /etc/caddy/sites/hello.Caddyfile --stdin --json failed: /etc/caddy/sites/hello.Caddyfile goes through a symlink on the host, which lpod leaves alone.');

    expect(routesKeptFor($this->environment, 'hello'))->sequence(fn ($route) => $route->host->toBe('old.home.arpa'));
});

it('gives a newly installed proxy every route Pods keeps, and reloads it once', function () {
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'hello']);
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'immich']);
    $lpod = fakeLpod()->respond('proxy routes --json', proxyWithoutLpodRoutes());

    $this->actingAs($this->owner)
        ->post(action([EnvironmentProxyController::class, 'store'], $this->environment), ['mode' => 'local', 'http_port' => 28080, 'https_port' => 28443])
        ->assertInertiaFlash('title', 'Proxy installed');

    expect(siteWrittenFor($lpod, 'hello')['file'])->toBe('hello.Caddyfile')
        ->and(siteWrittenFor($lpod, 'immich')['file'])->toBe('immich.Caddyfile')
        ->and(collect($lpod->recorded())->where('arguments', ['container', 'systemd-pods-proxy', 'exec', '--json', '--', 'caddy', 'reload', '--config', '/etc/caddy/Caddyfile']))->toHaveCount(1);
});

it('moves the routes into the wildcard site before the new Caddyfile, and reloads once', function () {
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'hello']);
    $lpod = fakeLpod()->respond('proxy routes --json', proxyWithoutLpodRoutes());

    $this->actingAs($this->owner)
        ->put(action([EnvironmentProxyController::class, 'update'], $this->environment), ['mode' => 'wildcard', 'domain' => 'home.example.com', 'dns_provider' => 'cloudflare', 'dns_token' => 'cf-token', 'http_port' => 80, 'https_port' => 443])
        ->assertInertiaFlash('type', 'success');

    expect(siteWrittenFor($lpod, 'hello')['file'])->toBe('hello.caddy')
        ->and(mountWriteAt($lpod, '/etc/caddy/sites/hello.caddy'))
        ->toBeLessThan(mountWriteAt($lpod, '/etc/caddy/.Caddyfile.pods'))
        ->and(collect($lpod->recorded())->where('arguments', ['container', 'systemd-pods-proxy', 'exec', '--json', '--', 'caddy', 'reload', '--config', '/etc/caddy/Caddyfile']))->toHaveCount(1);
});

it('leaves the routes where they are when the settings keep their layout', function () {
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'hello']);
    $lpod = fakeLpod()->respond('proxy routes --json', proxyWithoutLpodRoutes());

    $this->actingAs($this->owner)
        ->put(action([EnvironmentProxyController::class, 'update'], $this->environment), ['mode' => 'local', 'http_port' => 80, 'https_port' => 443])
        ->assertInertiaFlash('type', 'success');

    expect(siteWrittenFor($lpod, 'hello'))->toBeNull();
});

it('takes a removed application\'s routes off the proxy before removing it', function () {
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'immich']);
    $lpod = fakeLpod()->respond('proxy routes --json', proxyWithoutLpodRoutes());

    $this->actingAs($this->owner)
        ->delete(action([ApplicationController::class, 'destroy'], [$this->environment, 'immich']), ['confirmation' => 'immich'])
        ->assertRedirect();

    runDispatched(RemoveApplication::class);

    expect(siteWrittenFor($lpod, 'immich')['file'])->toBe('none')
        ->and(ranAt($lpod, fn (array $arguments): bool => array_slice($arguments, 0, 3) === ['pods-proxy', 'mount', 'remove']))
        ->toBeLessThan(ranAt($lpod, fn (array $arguments): bool => $arguments[0] === 'immich' && $arguments[1] === 'remove'));
});

it('still removes the application when the proxy cannot take its routes off, and says so', function () {
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'immich']);
    failProxyReload(fakeLpod()->respond('proxy routes --json', proxyWithoutLpodRoutes()));

    $this->actingAs($this->owner)
        ->delete(action([ApplicationController::class, 'destroy'], [$this->environment, 'immich']), ['confirmation' => 'immich'])
        ->assertRedirect();

    runDispatched(RemoveApplication::class);

    $task = ApplicationTask::sole();

    expect($task->status)->toBe(ApplicationTaskStatus::Completed)
        ->and($task->title())->toBe('immich is removed, but its routes are still on the proxy')
        ->and($task->steps[0])->toMatchArray(['step' => 'unroute', 'status' => 'warning'])
        ->and($task->steps[0]['message'])->toContain('Remove pods-proxy.container.d/pods-routes-immich.conf')
        ->and($this->environment->applicationRoutes()->count())->toBe(0);
});

/**
 * Has caddy validate in the proxy's container refuse its Caddyfile with the error.
 */
function failProxyValidation(FakeHostRunner $lpod, string $error): FakeHostRunner
{
    return $lpod->respond('container systemd-pods-proxy exec --json -- caddy validate *', json_encode([
        'contract' => 1, 'exit_code' => 1, 'stdout' => '', 'stderr' => $error,
    ]));
}

it('checks the proxy\'s Caddyfile with the new sites before reloading it', function () use ($helloRoutes) {
    $lpod = fakeLpod()->respond('proxy routes --json', proxyWithoutLpodRoutes());

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    $validate = ranAt($lpod, fn (array $arguments): bool => $arguments === ['container', 'systemd-pods-proxy', 'exec', '--json', '--', 'caddy', 'validate', '--config', '/etc/caddy/Caddyfile', '--adapter', 'caddyfile']);

    expect($validate)->toBeGreaterThan(mountWriteAt($lpod, '/etc/caddy/sites/hello.Caddyfile'))
        ->and(ranAt($lpod, fn (array $arguments): bool => in_array('reload', $arguments, true)))->toBeGreaterThan($validate);
});

it('puts back the sites the proxy had when Caddy refuses the new ones, and keeps the old routes', function () use ($helloRoutes) {
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'hello', 'host' => 'old.home.arpa']);
    $lpod = failProxyValidation(fakeLpod(), 'Error: adapting config using caddyfile: /etc/caddy/sites/hello.Caddyfile:3: unrecognized directive: sablier')
        ->respond('proxy routes --json', proxyWithoutLpodRoutes())
        ->respond('pods-proxy mount read /etc/caddy/sites/hello.Caddyfile --json', json_encode(['contract' => 1, 'file' => [
            'path' => '/etc/caddy/sites/hello.Caddyfile', 'host' => '/home/blue/.config/pods-proxy/sites/hello.Caddyfile', 'content' => "old.home.arpa {\n}\n",
        ]]))
        ->respond('pods-proxy mount read /etc/caddy/sites/hello.caddy --json', json_encode(['contract' => 1, 'file' => null]));

    saveHelloRoutes($this, $helloRoutes)
        ->assertInertiaFlash('type', 'error')
        ->assertInertiaFlash('description', 'The proxy refused the new routes, so it keeps the ones it had: Error: adapting config using caddyfile: /etc/caddy/sites/hello.Caddyfile:3: unrecognized directive: sablier.');

    expect(siteWrittenFor($lpod, 'hello'))->toBe(['file' => 'hello.Caddyfile', 'content' => "old.home.arpa {\n}\n"])
        ->and(routesKeptFor($this->environment, 'hello'))->sequence(fn ($route) => $route->host->toBe('old.home.arpa'));
    $lpod->assertRan(['pods-proxy', 'mount', 'remove', '/etc/caddy/sites/hello.caddy', '--json']);
    expect(collect($lpod->recorded())->pluck('arguments'))
        ->not->toContain(['container', 'systemd-pods-proxy', 'exec', '--json', '--', 'caddy', 'reload', '--config', '/etc/caddy/Caddyfile']);
});

it('removes a site the proxy didn\'t have when Caddy refuses it', function () use ($helloRoutes) {
    $lpod = failProxyValidation(fakeLpod(), 'Error: unrecognized directive: sablier')
        ->respond('proxy routes --json', proxyWithoutLpodRoutes())
        ->respond('pods-proxy mount read * --json', json_encode(['contract' => 1, 'file' => null]));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'error');

    expect(siteWrittenFor($lpod, 'hello'))->toBe(['file' => 'none', 'content' => null]);
});

it('doesn\'t check the sites of a stopped proxy, which has no container to check them in', function () use ($helloRoutes) {
    $lpod = fakeLpod()->respond('proxy routes --json', proxyWithoutLpodRoutes(['running' => false]));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    expect(ranAt($lpod, fn (array $arguments): bool => in_array('validate', $arguments, true)))->toBeFalse()
        ->and(ranAt($lpod, fn (array $arguments): bool => ($arguments[2] ?? null) === 'read'))->toBeFalse();
});

/**
 * A running container from a Quadlet, as "lpod containers --json" lists it.
 *
 * @return array<string, mixed>
 */
function runningContainer(string $name, string $image, string $application, string $quadlet, ?string $unit = null): array
{
    return [
        'id' => substr(md5($name), 0, 12), 'name' => $name, 'image' => $image, 'state' => 'running', 'health' => null, 'exit_code' => null,
        'application' => $application, 'quadlet' => $quadlet, 'unit' => $unit ?? str_replace('.container', '.service', $quadlet), 'pod' => null,
        'ports' => [], 'cpu' => null, 'memory' => null, 'memory_limit' => null, 'started_at' => null,
    ];
}

/**
 * A host where hello's container opted in to Sablier with the preset, and Sablier runs from a Quadlet on
 * its own network, with the plugin in the proxy.
 *
 * @param  list<array<string, mixed>>  $containers  in place of Sablier's running container
 */
function sleepingHello(FakeHostRunner $lpod, ?array $containers = null, string $modules = "http.handlers.reverse_proxy\nhttp.handlers.sablier\n"): FakeHostRunner
{

    return $lpod
        ->respond('proxy routes --json', proxyWithoutLpodRoutes())
        ->respond('hello files --json', lpodFiles([
            'hello.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\nNetwork=hello.network\n",
            'hello.network' => "[Network]\n",
            'hello.container.d/sleep.local.conf' => "[X-Sablier]\nEnable=true\n\n[Service]\nSuccessExitStatus=2 143\n",
        ]))
        ->respond('sablier files --json', lpodFiles([
            'sablier.container' => "[Container]\nImage=docker.io/sablierapp/sablier:1.22.1\nNetwork=sablier.network\nNetworkAlias=sablier\n",
            'sablier.network' => "[Network]\nNetworkName=systemd-sablier\n",
        ]))
        ->respond('containers --json*', json_encode(['contract' => 1, 'containers' => $containers ?? [
            runningContainer('systemd-sablier', 'docker.io/sablierapp/sablier:1.22.1', 'sablier', 'sablier.container'),
        ]]))
        ->respond('container systemd-pods-proxy exec --json -- caddy list-modules', json_encode(['contract' => 1, 'exit_code' => 0, 'stdout' => $modules, 'stderr' => '']));
}

it('sends the routes of an application that opted in to Sablier through it, and joins Sablier\'s network once', function () use ($helloRoutes) {
    $lpod = sleepingHello(fakeLpod());

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    $site = siteWrittenFor($lpod, 'hello')['content'];

    expect($site)->toContain(<<<'CADDY'
        	encode zstd gzip
        	route {
        		sablier http://systemd-sablier:10000 {
        			names hello.service
        			session_duration 30m
        			dynamic {
        				display_name hello
        			}
        		}
        		reverse_proxy systemd-hello:8000 {
        			stream_close_delay 5m
        		}
        	}
        }
        CADDY)
        ->and($site)->toContain("\tlog_skip @pods-monitor\n\treverse_proxy systemd-hello-mailpit:8025 {\n");
    $lpod->assertRan(fn (array $arguments, ?string $input): bool => ($arguments[3] ?? null) === 'pods-proxy.container.d/pods-routes-hello.conf'
        && str_ends_with((string) $input, "[Container]\nNetwork=hello.network\n"));
    $lpod->assertRan(fn (array $arguments, ?string $input): bool => ($arguments[3] ?? null) === 'pods-proxy.container.d/pods-sablier.conf'
        && str_ends_with((string) $input, "[Container]\nNetwork=sablier.network\n"));
});

it('names Sablier\'s network once for every application that sleeps, so the proxy still starts', function () use ($helloRoutes) {
    $this->environment->update(['sleeping_applications' => ['pods' => ['pods.container']]]);
    $lpod = sleepingHello(fakeLpod())->respond('pods-proxy files --json', json_encode(['contract' => 1, 'files' => [
        ['name' => 'pods-proxy.container', 'path' => '/home/blue/.config/containers/systemd/pods-proxy/pods-proxy.container', 'content' => "[Container]\n"],
        ['name' => 'pods-proxy.container.d/pods-routes-hello.conf', 'path' => '/home/blue/.config/containers/systemd/pods-proxy/pods-proxy.container.d/pods-routes-hello.conf', 'content' => helloDropIn()."Network=sablier.network\n"],
        ['name' => 'pods-proxy.container.d/pods-sablier.conf', 'path' => '/home/blue/.config/containers/systemd/pods-proxy/pods-proxy.container.d/pods-sablier.conf', 'content' => "# Written by Pods: lets the proxy reach Sablier by name.\n[Container]\nNetwork=sablier.network\n"],
    ]]));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    $lpod->assertRan(fn (array $arguments, ?string $input): bool => ($arguments[3] ?? null) === 'pods-proxy.container.d/pods-routes-hello.conf' && $input === helloDropIn());
    expect(ranAt($lpod, fn (array $arguments): bool => ($arguments[3] ?? null) === 'pods-proxy.container.d/pods-sablier.conf'))->toBeFalse()
        ->and($this->environment->refresh()->sleeping_applications)->toBe(['hello' => ['hello.container'], 'pods' => ['pods.container']]);
});

it('takes Sablier\'s network out of the routes drop-ins Pods before 2.9.2 left for other applications', function () use ($helloRoutes) {
    $dropIn = fn (string $application, string $content): array => ['name' => "pods-proxy.container.d/pods-routes-{$application}.conf", 'path' => "/home/blue/.config/containers/systemd/pods-proxy/pods-proxy.container.d/pods-routes-{$application}.conf", 'content' => $content];
    $lpod = sleepingHello(fakeLpod())->respond('pods-proxy files --json', json_encode(['contract' => 1, 'files' => [
        ['name' => 'pods-proxy.container', 'path' => '/home/blue/.config/containers/systemd/pods-proxy/pods-proxy.container', 'content' => "[Container]\n"],
        $dropIn('hello', helloDropIn()."Network=sablier.network\n"),
        $dropIn('whoami', "[Container]\nNetwork=whoami.network\nNetwork=sablier.network\n"),
        $dropIn('old', "[Container]\nNetwork=sablier.network\n"),
    ]]));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    $hello = collect($lpod->recorded())->filter(fn (array $command): bool => ($command['arguments'][3] ?? null) === 'pods-proxy.container.d/pods-routes-hello.conf');

    expect($hello)->toHaveCount(1)
        ->and($hello->first()['input'])->toBe(helloDropIn());
    $lpod->assertRan(fn (array $arguments, ?string $input): bool => ($arguments[3] ?? null) === 'pods-proxy.container.d/pods-routes-whoami.conf'
        && $input === "[Container]\nNetwork=whoami.network\n");
    $lpod->assertRan(['pods-proxy', 'files', 'remove', 'pods-proxy.container.d/pods-routes-old.conf', '--json']);
    $lpod->assertRan(fn (array $arguments, ?string $input): bool => ($arguments[3] ?? null) === 'pods-proxy.container.d/pods-sablier.conf'
        && str_ends_with((string) $input, "[Container]\nNetwork=sablier.network\n"));
});

it('leaves Sablier\'s network out of the routes drop-in of the application that runs Sablier', function () {
    $this->environment->update(['sleeping_applications' => ['hello' => ['hello.container']]]);
    $lpod = fakeLpod()
        ->respond('proxy routes --json', proxyWithoutLpodRoutes())
        ->respond('sablier files --json', lpodFiles([
            'sablier.container' => "[Container]\nImage=docker.io/sablierapp/sablier:1.22.1\nNetwork=sablier.network\nNetworkAlias=sablier\n",
            'sablier.network' => "[Network]\nNetworkName=systemd-sablier\n",
            'web.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\nNetwork=sablier.network\n",
        ]))
        ->respond('pods-proxy files --json', json_encode(['contract' => 1, 'files' => [
            ['name' => 'pods-proxy.container', 'path' => '/home/blue/.config/containers/systemd/pods-proxy/pods-proxy.container', 'content' => "[Container]\n"],
            ['name' => 'pods-proxy.container.d/pods-sablier.conf', 'path' => '/home/blue/.config/containers/systemd/pods-proxy/pods-proxy.container.d/pods-sablier.conf', 'content' => "[Container]\nNetwork=sablier.network\n"],
        ]]));

    $this->actingAs($this->owner)
        ->put(action([ApplicationRoutesController::class, 'update'], [$this->environment, 'sablier']), ['routes' => [
            ['role' => 'app', 'host' => 'sablier.home.arpa', 'upstream' => 'systemd-web:80'],
        ]])
        ->assertInertiaFlash('type', 'success');

    expect(ranAt($lpod, fn (array $arguments): bool => in_array($arguments[3] ?? null, ['pods-proxy.container.d/pods-routes-sablier.conf', 'pods-proxy.container.d/pods-sablier.conf'], true)))->toBeFalse()
        ->and($this->environment->refresh()->sleeping_applications)->toBe(['hello' => ['hello.container']]);
});

it('removes Sablier\'s network once no application sleeps', function () use ($helloRoutes) {
    $this->environment->update(['sleeping_applications' => ['hello' => ['hello.container']]]);
    $lpod = fakeLpod()
        ->respond('proxy routes --json', proxyWithoutLpodRoutes())
        ->respond('hello files --json', filesWithNetwork('hello'))
        ->respond('pods-proxy files --json', json_encode(['contract' => 1, 'files' => [
            ['name' => 'pods-proxy.container', 'path' => '/home/blue/.config/containers/systemd/pods-proxy/pods-proxy.container', 'content' => "[Container]\n"],
            ['name' => 'pods-proxy.container.d/pods-sablier.conf', 'path' => '/home/blue/.config/containers/systemd/pods-proxy/pods-proxy.container.d/pods-sablier.conf', 'content' => "[Container]\nNetwork=sablier.network\n"],
        ]]));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    $lpod->assertRan(['pods-proxy', 'files', 'remove', 'pods-proxy.container.d/pods-sablier.conf', '--json']);
    expect($this->environment->refresh()->sleeping_applications)->toBe([]);
});

it('puts Sablier inside the handlers of a proxy in the wildcard layout', function () use ($helloRoutes) {
    $lpod = sleepingHello(fakeLpod())->respond('proxy routes --json', proxyWithoutLpodRoutes(['layout' => 'handlers', 'domain' => 'home.example.com']));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    expect(siteWrittenFor($lpod, 'hello')['content'])->toContain("handle @hello {\n\tlog_name pods-visits-hello\n\tlog_skip @pods-hello-health\n\tlog_skip @pods-hello-monitor\n\troute {\n\t\tsablier http://systemd-sablier:10000 {\n");
});

it('wakes the unit lpod gives each Quadlet, ServiceName= from a drop-in included', function () use ($helloRoutes) {
    $lpod = sleepingHello(fakeLpod())
        ->respond('hello files --json', lpodFiles([
            'hello.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\nServiceName=hello-web\n\n[X-Sablier]\nEnable=yes\n",
            'hello-worker.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\n",
            'hello-worker.container.d/sleep.local.conf' => "[X-Sablier]\nEnable=true\n",
            'hello-worker.container.d/name.local.conf' => "[Service]\nServiceName=hello-jobs\n",
            'hello-mail.container' => "[Container]\nImage=docker.io/axllent/mailpit:latest\n",
        ], units: ['hello.container' => 'hello-web.service', 'hello-worker.container' => 'hello-jobs.service']));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    expect(siteWrittenFor($lpod, 'hello')['content'])->toContain("\t\t\tnames hello-jobs.service,hello-web.service\n");
});

it('leaves out a Quadlet lpod gives no unit, which Podman cannot read', function () use ($helloRoutes) {
    $lpod = sleepingHello(fakeLpod())
        ->respond('hello files --json', lpodFiles([
            'hello.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\n\n[X-Sablier]\nEnable=true\n",
            'hello-worker.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\n\n[X-Sablier]\nEnable=true\n",
        ], units: ['hello-worker.container' => null]));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    expect(siteWrittenFor($lpod, 'hello')['content'])->toContain("\t\t\tnames hello.service\n")
        ->not->toContain('hello-worker.service');
});

it('reads the directives lpod merged, with drop-ins Pods does not see and values a drop-in reset', function () use ($helloRoutes) {
    $lpod = sleepingHello(fakeLpod())
        ->respond('hello files --json', lpodFiles([
            'hello.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\n",
            'hello-worker.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\n\n[X-Sablier]\nEnable=true\n",
        ], effective: [
            // Opted in by a container.d drop-in every container shares, which APP files doesn't list.
            'hello.container' => ['Container' => ['Image' => ['docker.io/traefik/whoami:latest']], 'X-Sablier' => ['Enable' => ['true']]],
            // Opted out again by a drop-in whose empty Enable= resets it.
            'hello-worker.container' => ['Container' => ['Image' => ['docker.io/traefik/whoami:latest']], 'X-Sablier' => ['Enable' => []]],
        ]));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    expect(siteWrittenFor($lpod, 'hello')['content'])->toContain("\t\t\tnames hello.service\n")
        ->not->toContain('hello-worker.service');
});

it('wakes a unit only through the routes that reach it, and the ones no route reaches with the main route', function () use ($helloRoutes) {
    $lpod = sleepingHello(fakeLpod())
        ->respond('hello files --json', lpodFiles([
            'hello.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\nNetwork=hello.network\n",
            'hello-mailpit.container' => "[Container]\nImage=docker.io/axllent/mailpit:latest\nNetwork=hello.network\n\n[X-Sablier]\nEnable=true\n",
            'hello-worker.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\nContainerName=hello-jobs\n\n[X-Sablier]\nEnable=true\n",
            'hello.network' => "[Network]\n",
        ]));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    $site = siteWrittenFor($lpod, 'hello')['content'];

    expect($site)->toContain("\t\t\tnames hello-worker.service\n\t\t\tsession_duration 30m\n\t\t\tdynamic {")
        ->and($site)->toContain("\t\t\tnames hello-mailpit.service\n\t\t\tsession_duration 30m\n\t\t\tblocking {")
        ->and(substr_count($site, 'hello-mailpit.service'))->toBe(1);
});

it('wakes a pod through a route to the pod or one of its containers', function (string $upstream) {
    $lpod = sleepingHello(fakeLpod())
        ->respond('hello files --json', lpodFiles([
            'hello.pod' => "[Pod]\nPodName=hello\nNetwork=hello.network\n\n[X-Sablier]\nEnable=true\n",
            'hello-web.container' => "[Container]\nImage=docker.io/traefik/whoami:latest\nPod=hello.pod\n",
            'hello.network' => "[Network]\n",
        ]));

    saveHelloRoutes($this, [
        ['role' => 'app', 'host' => 'hello.home.arpa', 'upstream' => 'systemd-hello-mailpit:8025'],
        ['role' => 'web', 'host' => 'web.hello.home.arpa', 'upstream' => $upstream],
    ])->assertInertiaFlash('type', 'success');

    expect(siteWrittenFor($lpod, 'hello')['content'])->toContain("\t\t\tnames hello-pod.service\n\t\t\tsession_duration 30m\n\t\t\tblocking {")
        ->and($this->environment->refresh()->sleeping_applications)->toBe(['hello' => ['hello-web.container', 'hello.pod']]);
})->with(['the pod' => 'hello:8000', 'its container' => 'systemd-hello-web:8000']);

it('routes an application that opted in as usual while the host has no Sablier, or the proxy lacks the plugin', function (?array $containers, string $modules) use ($helloRoutes) {
    $lpod = sleepingHello(fakeLpod(), $containers, $modules);

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    expect(siteWrittenFor($lpod, 'hello')['content'])->not->toContain('sablier');
    $lpod->assertRan(fn (array $arguments, ?string $input): bool => ($arguments[3] ?? null) === 'pods-proxy.container.d/pods-routes-hello.conf'
        && str_ends_with((string) $input, "[Container]\nNetwork=hello.network\n"));
})->with([
    'Sablier stopped' => [[], "http.handlers.sablier\n"],
    'no plugin' => [null, "http.handlers.reverse_proxy\n"],
]);

it('neither writes, checks nor reloads sites that stay the same', function () use ($helloRoutes) {
    $lpod = fakeLpod()->respond('proxy routes --json', proxyWithoutLpodRoutes());
    saveHelloRoutes($this, $helloRoutes);
    $site = siteWrittenFor($lpod, 'hello')['content'];

    $lpod = fakeLpod()
        ->respond('proxy routes --json', proxyWithoutLpodRoutes())
        ->respond('pods-proxy mount read /etc/caddy/sites/hello.Caddyfile --json', json_encode(['contract' => 1, 'file' => [
            'path' => '/etc/caddy/sites/hello.Caddyfile', 'host' => '/home/blue/.config/pods-proxy/sites/hello.Caddyfile', 'content' => $site,
        ]]))
        ->respond('pods-proxy mount read /etc/caddy/sites/hello.caddy --json', json_encode(['contract' => 1, 'file' => null]));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    expect(siteWrittenFor($lpod, 'hello'))->toBeNull()
        ->and(ranAt($lpod, fn (array $arguments): bool => in_array('validate', $arguments, true) || in_array('reload', $arguments, true)))->toBeFalse();
});

it('takes Sablier out of the other applications\' routes before removing it, since its network goes with it', function () {
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'hello', 'host' => 'hello.home.arpa', 'upstream' => 'systemd-hello:8000']);
    $lpod = sleepingHello(fakeLpod())->respond('pods-proxy files --json', json_encode(['contract' => 1, 'files' => [
        ['name' => 'pods-proxy.container', 'path' => '/home/blue/.config/containers/systemd/pods-proxy/pods-proxy.container', 'content' => "[Container]\n"],
        ['name' => 'pods-proxy.container.d/pods-routes-hello.conf', 'path' => '/home/blue/.config/containers/systemd/pods-proxy/pods-proxy.container.d/pods-routes-hello.conf', 'content' => helloDropIn()],
        ['name' => 'pods-proxy.container.d/pods-sablier.conf', 'path' => '/home/blue/.config/containers/systemd/pods-proxy/pods-proxy.container.d/pods-sablier.conf', 'content' => "[Container]\nNetwork=sablier.network\n"],
    ]]));

    $this->actingAs($this->owner)
        ->delete(action([ApplicationController::class, 'destroy'], [$this->environment, 'sablier']), ['confirmation' => 'sablier'])
        ->assertRedirect();

    runDispatched(RemoveApplication::class);

    $dropIn = ranAt($lpod, fn (array $arguments): bool => $arguments === ['pods-proxy', 'files', 'remove', 'pods-proxy.container.d/pods-sablier.conf', '--json']);

    expect(siteWrittenFor($lpod, 'hello')['content'])->not->toContain('sablier')
        ->and($dropIn)->toBeLessThan(ranAt($lpod, fn (array $arguments): bool => $arguments[0] === 'sablier' && $arguments[1] === 'remove'))
        ->and(ApplicationTask::sole()->status)->toBe(ApplicationTaskStatus::Completed);
});

it('leaves the other routes alone when removing an application they don\'t join', function () {
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'hello']);
    $lpod = sleepingHello(fakeLpod())->respond('pods-proxy files --json', proxyFilesWithDropIn(helloDropIn()));

    $this->actingAs($this->owner)
        ->delete(action([ApplicationController::class, 'destroy'], [$this->environment, 'sablier']), ['confirmation' => 'sablier'])
        ->assertRedirect();

    runDispatched(RemoveApplication::class);

    expect(siteWrittenFor($lpod, 'hello'))->toBeNull();
});

it('remembers which applications sleep with Sablier, and forgets one that no longer does', function () use ($helloRoutes) {
    $this->environment->update(['sleeping_applications' => ['immich' => ['immich.pod', 'immich-server.container'], 'old' => []]]);
    $lpod = sleepingHello(fakeLpod());

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    expect($this->environment->refresh()->sleeping_applications)->toBe(['hello' => ['hello.container'], 'immich' => ['immich.pod', 'immich-server.container'], 'old' => []]);

    Cache::flush();
    $lpod->respond('containers --json*', json_encode(['contract' => 1, 'containers' => []]));

    saveHelloRoutes($this, $helloRoutes)->assertInertiaFlash('type', 'success');

    expect($this->environment->refresh()->sleeping_applications)->toBe(['immich' => ['immich.pod', 'immich-server.container'], 'old' => []]);
});
