<?php

declare(strict_types=1);

use Domain\Applications\Models\ApplicationRoute;
use Domain\Environments\Models\Environment;
use Domain\Environments\Models\ProxyConfiguration;
use Integrations\Ssh\HostResult;
use Integrations\Ssh\Testing\FakeHostRunner;

beforeEach(function () {
    $this->environment = Environment::factory()->create(['is_local' => true]);
});

/**
 * A host without the proxy yet: lpod has no routes or settings of its own for it.
 */
function hostWithoutProxy(): FakeHostRunner
{
    return fakeLpod()
        ->respond('proxy routes --json', json_encode(['contract' => 1, 'proxy' => ['installed' => false, 'running' => false, 'layout' => 'sites', 'domain' => null], 'routes' => []]))
        ->respond('proxy settings --json', json_encode(['contract' => 1, 'proxy' => ['installed' => false, 'running' => false], 'settings' => ['managed' => false, 'mode' => null], 'host' => ['scope' => 'rootless', 'unprivileged_port_start' => 80]]));
}

it('installs the proxy, sets it up, and routes the host to Pods', function () {
    hostWithoutProxy();

    $this->artisan('pods:proxy', ['--mode' => 'http', '--http-port' => '28080', '--host' => 'Pods.Example.com'])
        ->expectsOutputToContain('Installing the Pods proxy...')
        ->expectsOutputToContain('Routing Pods.Example.com to Pods...')
        ->assertSuccessful();

    expect($this->environment->installations()->sole()->application)->toBe('pods-proxy')
        ->and($this->environment->proxyConfiguration()->sole()->settings())->toMatchArray(['mode' => 'http', 'http_port' => 28080, 'https_port' => null])
        ->and(routesKeptFor($this->environment, 'pods'))->toBe([['role' => 'app', 'host' => 'pods.example.com', 'upstream' => 'systemd-pods:8000', 'main' => true, 'via' => null]]);
});

it('keeps the settings and routes set in Pods, and only delivers them', function () {
    ProxyConfiguration::factory()->for($this->environment)->create(['mode' => 'local']);
    ApplicationRoute::factory()->for($this->environment)->create(['application' => 'pods', 'host' => 'pods.home.arpa', 'upstream' => 'systemd-pods:8000']);
    $this->environment->update(['proxy_imported_at' => now(), 'routes_imported_at' => now()]);
    $lpod = fakeLpod()->respond('proxy routes --json', json_encode(['contract' => 1, 'proxy' => ['installed' => true, 'running' => true, 'layout' => 'sites', 'domain' => null], 'routes' => []]));

    $this->artisan('pods:proxy', ['--mode' => 'letsencrypt', '--host' => 'pods.example.com'])
        ->expectsOutputToContain('The proxy keeps the settings it has.')
        ->assertSuccessful();

    expect($this->environment->proxyConfiguration()->sole()->mode)->toBe('local')
        ->and(routesKeptFor($this->environment, 'pods')[0]['host'])->toBe('pods.home.arpa')
        ->and(collect($lpod->recorded())->pluck('arguments'))
        ->not->toContain(['quadlet', 'install', 'pods-proxy', '--stdin', '--json'])
        ->not->toContain(['pods-proxy', 'mount', 'write', '/etc/caddy/.Caddyfile.pods', '--stdin', '--json']);
    $lpod->assertRan(['pods-proxy', 'mount', 'write', '/etc/caddy/sites/pods.Caddyfile', '--stdin', '--json']);
});

it('needs the local environment', function () {
    $this->environment->delete();
    $lpod = fakeLpod();

    $this->artisan('pods:proxy')
        ->expectsOutputToContain('run pods:install first')
        ->assertFailed();

    $lpod->assertNothingRan();
});

it('refuses settings it can\'t set up, before asking the host', function (array $options) {
    $lpod = fakeLpod();

    $this->artisan('pods:proxy', $options)->assertFailed();

    $lpod->assertNothingRan();
})->with([
    'the wildcard mode' => [['--mode' => 'wildcard']],
    'the same ports' => [['--http-port' => '443']],
    'a host that is no hostname' => [['--host' => 'pods example.com']],
]);

it('says why lpod couldn\'t set the proxy up', function () {
    hostWithoutProxy()->respond('quadlet install *', new HostResult(1, '', 'pods-proxy.container already exists'));

    $this->artisan('pods:proxy')
        ->expectsOutputToContain('pods-proxy.container already exists')
        ->assertFailed();
});
