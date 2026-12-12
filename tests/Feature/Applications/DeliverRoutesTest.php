<?php

declare(strict_types=1);

use Domain\Applications\Enums\ApplicationTaskStatus;
use Domain\Applications\Jobs\RemoveApplication;
use Domain\Applications\Models\ApplicationRoute;
use Domain\Applications\Models\ApplicationTask;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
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
 * What "lpod proxy routes --json" says about the proxy, with no routes of lpod's own.
 *
 * @param  array<string, mixed>  $proxy
 */
function proxyWithoutLpodRoutes(array $proxy = []): string
{
    return json_encode(['contract' => 1, 'proxy' => ['installed' => true, 'running' => true, 'layout' => 'sites', 'domain' => null, ...$proxy], 'routes' => []]);
}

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
