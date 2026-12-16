<?php

declare(strict_types=1);

use Domain\Environments\Models\Environment;
use Domain\Environments\Models\ProxyConfiguration;
use Domain\Users\Models\User;
use Foundation\Settings\ProxySettings;
use Integrations\Ssh\HostResult;
use Integrations\Ssh\Testing\FakeHostRunner;
use Modules\Web\Environments\Controllers\EnvironmentProxyController;
use Modules\Web\Environments\Controllers\EnvironmentSettingsController;

beforeEach(function () {
    $this->owner = User::factory()->create()->assignRole('super-admin');
    $this->environment = Environment::factory()->create(['name' => 'Home Server']);
});

/**
 * A throwaway self-signed root certificate, made for the test, so no certificate from a real host
 * is kept in the repository. Shaped like the one Caddy's local authority writes to root.crt.
 */
function sampleCaddyRootCertificate(): string
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $request = openssl_csr_new(['commonName' => 'Pods Test Local Authority - ECC Root'], $key);
    $certificate = openssl_csr_sign($request, null, $key, days: 1);

    openssl_x509_export($certificate, $pem);

    return $pem;
}

/**
 * The proxy settings Pods keeps for the host.
 *
 * @return array<string, mixed>|null
 */
function proxySettingsKept(Environment $environment): ?array
{
    return $environment->proxyConfiguration()->first()?->settings();
}

/**
 * The new Caddyfile Pods wrote next to the proxy's, to check it before it replaces the old one.
 */
function caddyfileWritten(FakeHostRunner $lpod): ?string
{
    return collect($lpod->recorded())
        ->first(fn (array $call): bool => $call['arguments'] === ['pods-proxy', 'mount', 'write', '/etc/caddy/.Caddyfile.pods', '--stdin', '--json'])['input'] ?? null;
}

/**
 * What "caddy validate" says about a Caddyfile the proxy refuses.
 */
function caddyRefuses(string $error): string
{
    return json_encode(['contract' => 1, 'exit_code' => 1, 'stdout' => '', 'stderr' => $error]);
}

/**
 * The secrets of the host, with the DNS token among them.
 */
function secretsWithDnsToken(): string
{
    $secrets = json_decode(lpodFixture('secrets'), true);
    $secrets['secrets'][] = ['name' => 'pods-proxy-dns-token', 'driver' => 'file', 'updated_at' => '2026-11-17T15:25:00+00:00', 'used_by' => ['pods-proxy']];

    return json_encode($secrets);
}

it('shows the settings of the proxy, as Pods took them in from the host', function () {
    $lpod = fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'))->respond('secrets --json', secretsWithDnsToken());
    $this->environment->update(['facts' => [...json_decode(lpodFixture('version'), true), 'unprivileged_port_start' => 80]]);

    $this->actingAs($this->owner)
        ->get(action([EnvironmentSettingsController::class, 'show'], $this->environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('proxy', fn ($reload) => $reload
            ->where('proxy.error', null)
            ->where('proxy.data', [
                'installed' => true,
                'running' => true,
                'managed' => true,
                'mode' => 'wildcard',
                'email' => 'you@example.com',
                'domain' => 'home.example.com',
                'dns_provider' => 'cloudflare',
                'resolvers' => '1.1.1.1',
                'image' => null,
                'http_port' => 80,
                'https_port' => 443,
                'dns_token' => true,
                'rootless' => true,
                'unprivileged_port_start' => 80,
            ])));

    $lpod->assertRan(['proxy', 'settings', '--json']);
    expect($this->environment->refresh()->proxy_imported_at)->not->toBeNull()
        ->and(proxySettingsKept($this->environment))->toMatchArray(['mode' => 'wildcard', 'domain' => 'home.example.com']);
});

it('shows the settings Pods keeps, not the host\'s, once it took them in', function () {
    ProxyConfiguration::factory()->for($this->environment)->create(['mode' => 'http', 'http_port' => 28080, 'https_port' => null]);
    $this->environment->update(['proxy_imported_at' => now()]);
    $lpod = fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'));

    $this->actingAs($this->owner)
        ->get(action([EnvironmentSettingsController::class, 'show'], $this->environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('proxy', fn ($reload) => $reload
            ->where('proxy.data.mode', 'http')
            ->where('proxy.data.http_port', 28080)
            ->where('proxy.data.https_port', null)
            ->where('proxy.data.dns_token', false)));

    expect(collect($lpod->recorded())->pluck('arguments')->contains(['proxy', 'settings', '--json']))->toBeFalse();
});

it('says what rootless Podman may publish from the host\'s facts', function (?array $facts, bool $rootless, ?int $port) {
    ProxyConfiguration::factory()->for($this->environment)->create();
    $this->environment->update(['proxy_imported_at' => now(), 'facts' => $facts]);
    fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'));

    $this->actingAs($this->owner)
        ->get(action([EnvironmentSettingsController::class, 'show'], $this->environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('proxy', fn ($reload) => $reload
            ->where('proxy.data.rootless', $rootless)
            ->where('proxy.data.unprivileged_port_start', $port)));
})->with([
    'rootless' => [['scope' => 'rootless', 'unprivileged_port_start' => 1024], true, 1024],
    'rootful' => [['scope' => 'rootful'], false, null],
    'not verified yet' => [null, true, null],
]);

it('gives the settings page the proxy defaults, for a host without a proxy', function () {
    fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'));
    app(ProxySettings::class)->fill(['mode' => 'local', 'http_port' => 28080, 'https_port' => 28443])->save();

    $this->actingAs($this->owner)
        ->get(action([EnvironmentSettingsController::class, 'show'], $this->environment))
        ->assertInertia(fn ($page) => $page
            ->where('proxyDefaults.mode', 'local')
            ->where('proxyDefaults.http_port', 28080)
            ->where('proxyDefaults.https_port', 28443)
            ->missing('proxyDefaults.dns_token'));
});

it('shows the error when lpod cannot read the settings of the proxy', function () {
    fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'))->respond('proxy settings --json', new HostResult(1, '', 'Failed to connect to bus'));

    $this->actingAs($this->owner)
        ->get(action([EnvironmentSettingsController::class, 'show'], $this->environment))
        ->assertInertia(fn ($page) => $page->loadDeferredProps('proxy', fn ($reload) => $reload
            ->where('proxy.data', null)
            ->where('proxy.error', fn (string $error) => str_contains($error, 'Failed to connect to bus'))));
});

it('saves the settings of the proxy, with the DNS token only on stdin', function () {
    $this->travelTo('2026-11-17 15:25:46');
    $lpod = fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'))->respond('pods-proxy mount read /etc/caddy/Caddyfile --json', json_encode(['contract' => 1, 'file' => ['path' => '/etc/caddy/Caddyfile', 'host' => '/home/blue/.config/pods-proxy/Caddyfile', 'content' => "example.com {\n}\n"]]));

    $this->actingAs($this->owner)
        ->put(action([EnvironmentProxyController::class, 'update'], $this->environment), [
            'mode' => 'wildcard',
            'email' => 'you@example.com',
            'domain' => 'Home.Example.com',
            'dns_provider' => 'cloudflare',
            'dns_token' => 'cf-token',
            'resolvers' => '1.1.1.1',
            'http_port' => 80,
            'https_port' => 443,
            'image' => null,
        ])
        ->assertRedirect()
        ->assertInertiaFlash('type', 'success')
        ->assertInertiaFlash('description', 'Pods wrote the Caddyfile and the drop-in of the proxy, and reloaded it. Your own Caddyfile is kept as ~/.config/pods-proxy/Caddyfile.20261117152546.backup.');

    expect(proxySettingsKept($this->environment))->toBe([
        'mode' => 'wildcard',
        'email' => 'you@example.com',
        'domain' => 'home.example.com',
        'dns_provider' => 'cloudflare',
        'resolvers' => '1.1.1.1',
        'http_port' => 80,
        'https_port' => 443,
        'image' => null,
    ]);
    $lpod->assertRan(fn (array $arguments, ?string $input): bool => $arguments === ['secret', 'create', 'pods-proxy-dns-token', '--driver', 'file', '--replace', '--stdin', '--json'] && $input === 'cf-token');
    $lpod->assertRan(fn (array $arguments, ?string $input): bool => $arguments === ['pods-proxy', 'mount', 'write', '/etc/caddy/Caddyfile.20261117152546.backup', '--stdin', '--json'] && $input === "example.com {\n}\n");
    $lpod->assertRan(['pods-proxy', 'mount', 'rename', '/etc/caddy/.Caddyfile.pods', '/etc/caddy/Caddyfile', '--json']);

    foreach ($lpod->recorded() as $call) {
        expect($call['arguments'])->not->toContain('cf-token');
    }
});

it('leaves out what the mode does not use, and keeps the DNS token on the host when none is given', function () {
    $lpod = fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'));

    $this->actingAs($this->owner)
        ->put(action([EnvironmentProxyController::class, 'update'], $this->environment), [
            'mode' => 'http',
            'domain' => 'home.example.com',
            'dns_provider' => 'cloudflare',
            'dns_token' => 'cf-token',
            'http_port' => 28080,
            'https_port' => 28080,
        ])
        ->assertSessionHasNoErrors()
        ->assertInertiaFlash('description', 'Pods wrote the Caddyfile and the drop-in of the proxy, and reloaded it.');

    expect(proxySettingsKept($this->environment))->toBe([
        'mode' => 'http',
        'email' => null,
        'domain' => null,
        'dns_provider' => null,
        'resolvers' => null,
        'http_port' => 28080,
        'https_port' => null,
        'image' => null,
    ])->and(collect($lpod->recorded())->pluck('arguments')->pluck(0))->not->toContain('secret');
});

it('validates the settings of the proxy', function (array $settings, string $field) {
    $lpod = fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'));

    $this->actingAs($this->owner)
        ->put(action([EnvironmentProxyController::class, 'update'], $this->environment), [
            'mode' => 'letsencrypt',
            'http_port' => 80,
            'https_port' => 443,
            ...$settings,
        ])
        ->assertSessionHasErrors($field);

    $lpod->assertNothingRan();
})->with([
    'an unknown mode' => [['mode' => 'acme'], 'mode'],
    'an invalid email' => [['email' => 'you'], 'email'],
    'a wildcard without a domain' => [['mode' => 'wildcard', 'dns_provider' => 'cloudflare'], 'domain'],
    'a wildcard domain of one label' => [['mode' => 'wildcard', 'domain' => 'example', 'dns_provider' => 'cloudflare'], 'domain'],
    'an unknown DNS provider' => [['mode' => 'wildcard', 'domain' => 'home.example.com', 'dns_provider' => 'route53'], 'dns_provider'],
    'a token with whitespace' => [['mode' => 'wildcard', 'domain' => 'home.example.com', 'dns_provider' => 'cloudflare', 'dns_token' => "a\nb"], 'dns_token'],
    'resolvers with other characters' => [['mode' => 'wildcard', 'domain' => 'home.example.com', 'dns_provider' => 'cloudflare', 'resolvers' => '1.1.1.1; reboot'], 'resolvers'],
    'a port out of range' => [['http_port' => 70000], 'http_port'],
    'the same port twice' => [['https_port' => 80], 'https_port'],
    'an image with spaces' => [['image' => 'caddy 2'], 'image'],
]);

it('refuses the wildcard mode without a DNS token, before changing anything', function () {
    $lpod = fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'));

    $this->actingAs($this->owner)
        ->put(action([EnvironmentProxyController::class, 'update'], $this->environment), [
            'mode' => 'wildcard',
            'domain' => 'home.example.com',
            'dns_provider' => 'cloudflare',
            'http_port' => 80,
            'https_port' => 443,
        ])
        ->assertInertiaFlash('type', 'error')
        ->assertInertiaFlash('title', 'Proxy settings not saved')
        ->assertInertiaFlash('description', 'The wildcard mode needs an API token of cloudflare for the DNS challenge, and this host has none yet: enter it.');

    expect(caddyfileWritten($lpod))->toBeNull()
        ->and(collect($lpod->recorded())->pluck('arguments')->pluck(1))->not->toContain('files');
});

it('keeps the old Caddyfile and settings when the proxy refuses the new one', function () {
    ProxyConfiguration::factory()->for($this->environment)->create(['mode' => 'local']);
    $this->environment->update(['proxy_imported_at' => now()]);
    $lpod = fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'))->respond('container systemd-pods-proxy exec --json -- caddy validate *', caddyRefuses('Error: adapting config using caddyfile: unrecognized global option: emial'));

    $this->actingAs($this->owner)
        ->put(action([EnvironmentProxyController::class, 'update'], $this->environment), ['mode' => 'letsencrypt', 'http_port' => 80, 'https_port' => 443])
        ->assertInertiaFlash('type', 'error')
        ->assertInertiaFlash('description', 'The proxy refused its new Caddyfile: Error: adapting config using caddyfile: unrecognized global option: emial.');

    expect(proxySettingsKept($this->environment)['mode'])->toBe('local');
    $lpod->assertRan(['pods-proxy', 'mount', 'remove', '/etc/caddy/.Caddyfile.pods', '--json']);
    expect(collect($lpod->recorded())->pluck('arguments')->pluck(2))->not->toContain('rename');
});

it('writes the Caddyfile of the mode, and the drop-in with its ports and image', function () {
    $lpod = proxyOnHost(fakeLpod());

    $this->actingAs($this->owner)
        ->put(action([EnvironmentProxyController::class, 'update'], $this->environment), ['mode' => 'local', 'email' => 'you@example.com', 'http_port' => 28080, 'https_port' => 28443])
        ->assertInertiaFlash('type', 'success');

    expect(caddyfileWritten($lpod))->toBe(<<<'CADDY'
        # Written by Pods from the proxy settings of this host.
        # Saving them again replaces this file, so add your own sites in sites/*.Caddyfile.
        {
        	admin unix//config/admin.sock|0600
        	email you@example.com
        	local_certs
        }

        import sites/*.Caddyfile

        CADDY);
    $lpod->assertRan(fn (array $arguments, ?string $input): bool => $arguments === ['pods-proxy', 'files', 'write', 'pods-proxy.container.d/pods-proxy.conf', '--stdin', '--json']
        && $input === "# Written by Pods from the proxy settings of this host: its ports, image, DNS token and visits folder.\n[Container]\nPublishPort=\nEnvironment=\nSecret=\nPublishPort=28080:80\nPublishPort=28443:443\nPublishPort=28443:443/udp\nImage=ghcr.io/foxws/pods-proxy:main\nVolume=%h/.local/state/pods/visits:/var/log/pods-visits:rw,z\nDNSSearch=.\n\n[Service]\nExecStartPre=/usr/bin/env mkdir -p %h/.local/state/pods/visits\n");
});

it('runs the image PODS_PROXY_IMAGE names when the settings name none, and shows it on the page', function () {
    config(['services.pods.proxy_image' => 'registry.example.com/caddy:2.11']);
    $lpod = fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'));

    $this->actingAs($this->owner)
        ->get(action([EnvironmentSettingsController::class, 'show'], $this->environment))
        ->assertInertia(fn ($page) => $page->where('proxyImage', 'registry.example.com/caddy:2.11'));

    $this->actingAs($this->owner)
        ->put(action([EnvironmentProxyController::class, 'update'], $this->environment), ['mode' => 'local', 'http_port' => 80, 'https_port' => 443])
        ->assertInertiaFlash('type', 'success');

    $lpod->assertRan(fn (array $arguments, ?string $input): bool => ($arguments[2] ?? null) === 'write' && str_contains((string) $input, "\nImage=registry.example.com/caddy:2.11\n"));
});

it('writes the wildcard site, and restarts on its new image before the Caddyfile is checked there', function () {
    $lpod = proxyOnHost(fakeLpod())->respond('secrets --json', secretsWithDnsToken());

    $this->actingAs($this->owner)
        ->put(action([EnvironmentProxyController::class, 'update'], $this->environment), ['mode' => 'wildcard', 'domain' => 'home.example.com', 'dns_provider' => 'cloudflare', 'resolvers' => '1.1.1.1', 'http_port' => 80, 'https_port' => 443])
        ->assertInertiaFlash('type', 'success');

    $commands = collect($lpod->recorded())->pluck('arguments');
    $dropIn = $commands->search(['pods-proxy', 'files', 'write', 'pods-proxy.container.d/pods-proxy.conf', '--stdin', '--json']);
    $restart = $commands->search(['pods-proxy', 'restart', '--json']);
    $caddyfile = mountWriteAt($lpod, '/etc/caddy/.Caddyfile.pods');

    expect($dropIn)->toBeInt()
        ->and($restart)->toBeGreaterThan($dropIn)
        ->and($caddyfile)->toBeGreaterThan($restart)
        ->and(caddyfileWritten($lpod))->toContain("\tacme_dns cloudflare {env.CLOUDFLARE_API_TOKEN}\n", "*.home.example.com {\n\ttls {\n\t\tresolvers 1.1.1.1\n\t}\n", "\timport sites/*.caddy\n");
    $lpod->assertRan(fn (array $arguments, ?string $input): bool => ($arguments[2] ?? null) === 'write' && str_contains((string) $input, "Image=ghcr.io/foxws/pods-proxy:main\nSecret=pods-proxy-dns-token,type=env,target=CLOUDFLARE_API_TOKEN\n"));
});

it('resets the ports, environment and secret of lpod\'s own drop-in of a host from Pods 1.x, which lpod doesn\'t list', function () {
    $lpod = fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'))->respond('pods-proxy files --json', proxyFilesFromPods1());

    $this->actingAs($this->owner)
        ->put(action([EnvironmentProxyController::class, 'update'], $this->environment), ['mode' => 'letsencrypt', 'http_port' => 8080, 'https_port' => 8443])
        ->assertInertiaFlash('type', 'success');

    $lpod->assertRan(fn (array $arguments, ?string $input): bool => ($arguments[2] ?? null) === 'write' && str_contains((string) $input, "[Container]\nPublishPort=\nEnvironment=\nSecret=\nPublishPort=8080:80\n"));
});

it('installs the proxy from Pods\' repository, then gives it its settings', function () {
    $lpod = fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'));

    $this->actingAs($this->owner)
        ->post(action([EnvironmentProxyController::class, 'store'], $this->environment), [
            'mode' => 'local',
            'http_port' => 28080,
            'https_port' => 28443,
        ])
        ->assertRedirect()
        ->assertInertiaFlash('type', 'success')
        ->assertInertiaFlash('title', 'Proxy installed');

    $commands = collect($lpod->recorded())->pluck('arguments');
    $fetch = $commands->search(['quadlet', 'fetch', 'https://github.com/foxws/pods', '--ref', config('catalog.proxy.reference'), '--path', 'containers/proxy', '--json']);
    $install = $commands->search(['quadlet', 'install', 'pods-proxy', '--stdin', '--json']);
    $dropIn = $commands->search(['pods-proxy', 'files', 'write', 'pods-proxy.container.d/pods-proxy.conf', '--stdin', '--json']);

    expect($fetch)->toBeInt()
        ->and($install)->toBeGreaterThan($fetch)
        ->and($dropIn)->toBeGreaterThan($install)
        ->and(proxySettingsKept($this->environment))->toMatchArray(['mode' => 'local', 'http_port' => 28080, 'https_port' => 28443])
        ->and($this->environment->installations()->sole())
        ->application->toBe('pods-proxy')
        ->repository->toBe('https://github.com/foxws/pods')
        ->reference->toBe(config('catalog.proxy.reference'))
        ->path->toBe('containers/proxy')
        ->commit->toBe('a41f9c2');
});

it('says so, and keeps the installed proxy and the host\'s settings, when its new ones cannot be written', function () {
    fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'))->respond('container systemd-pods-proxy exec --json -- caddy validate *', caddyRefuses('Error: open /etc/caddy/.Caddyfile.pods: permission denied'));

    $this->actingAs($this->owner)
        ->post(action([EnvironmentProxyController::class, 'store'], $this->environment), [
            'mode' => 'letsencrypt',
            'http_port' => 80,
            'https_port' => 443,
        ])
        ->assertInertiaFlash('type', 'error')
        ->assertInertiaFlash('title', 'Proxy installed, but its settings weren\'t saved');

    expect($this->environment->installations()->sole()->application)->toBe('pods-proxy')
        ->and(proxySettingsKept($this->environment)['mode'])->toBe('wildcard');
});

it('neither saves settings nor starts anything when the proxy cannot be installed', function () {
    $lpod = fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'))->respond('quadlet install *', new HostResult(1, '', 'pods-proxy.container already exists'));

    $this->actingAs($this->owner)
        ->post(action([EnvironmentProxyController::class, 'store'], $this->environment), [
            'mode' => 'letsencrypt',
            'http_port' => 80,
            'https_port' => 443,
        ])
        ->assertInertiaFlash('type', 'error')
        ->assertInertiaFlash('title', 'Proxy not installed');

    expect(proxySettingsKept($this->environment))->toBeNull()
        ->and(caddyfileWritten($lpod))->toBeNull()
        ->and(collect($lpod->recorded())->pluck('arguments'))->not->toContain(['pods-proxy', 'up', '--json']);
});

it('downloads the root certificate of the proxy', function () {
    fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'))->respond('container systemd-pods-proxy exec --json -- cat /data/caddy/pki/authorities/local/root.crt', json_encode([
        'contract' => 1,
        'exit_code' => 0,
        'stdout' => sampleCaddyRootCertificate(),
        'stderr' => '',
    ]));

    $response = $this->actingAs($this->owner)
        ->get(action([EnvironmentProxyController::class, 'certificate'], $this->environment))
        ->assertSuccessful()
        ->assertHeader('Content-Type', 'application/x-x509-ca-cert')
        ->assertDownload('pods-proxy-home-server.crt');

    expect($response->getContent())->toStartWith("-----BEGIN CERTIFICATE-----\n")->toEndWith("-----END CERTIFICATE-----\n");
});

it('says so when the proxy has no local certificate yet', function () {
    fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'))->respond('container systemd-pods-proxy exec --json -- cat *', json_encode(['contract' => 1, 'exit_code' => 1, 'stdout' => '', 'stderr' => 'cat: can\'t open \'/data/caddy/pki/authorities/local/root.crt\': No such file or directory']));

    $this->actingAs($this->owner)
        ->get(action([EnvironmentProxyController::class, 'certificate'], $this->environment))
        ->assertRedirect()
        ->assertInertiaFlash('title', 'No certificate yet');
});

it('forbids users who are not the owner to change the proxy', function () {
    $lpod = fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'));
    $user = User::factory()->create();
    $settings = ['mode' => 'letsencrypt', 'http_port' => 80, 'https_port' => 443];

    $this->actingAs($user)->post(action([EnvironmentProxyController::class, 'store'], $this->environment), $settings)->assertForbidden();
    $this->actingAs($user)->put(action([EnvironmentProxyController::class, 'update'], $this->environment), $settings)->assertForbidden();
    $this->actingAs($user)->get(action([EnvironmentProxyController::class, 'certificate'], $this->environment))->assertForbidden();

    $lpod->assertNothingRan();
});

it('writes the first Caddyfile of a proxy that has none, with no backup', function () {
    $lpod = fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'))->respond('pods-proxy mount read /etc/caddy/Caddyfile --json', json_encode(['contract' => 1, 'file' => null]));

    $this->actingAs($this->owner)
        ->put(action([EnvironmentProxyController::class, 'update'], $this->environment), ['mode' => 'local', 'http_port' => 80, 'https_port' => 443])
        ->assertInertiaFlash('description', 'Pods wrote the Caddyfile and the drop-in of the proxy, and reloaded it.');

    $lpod->assertRan(['pods-proxy', 'mount', 'rename', '/etc/caddy/.Caddyfile.pods', '/etc/caddy/Caddyfile', '--json']);
    expect(collect($lpod->recorded())->pluck('arguments')->filter(fn (array $arguments): bool => ($arguments[2] ?? null) === 'write' && str_ends_with((string) ($arguments[3] ?? ''), '.backup')))->toBeEmpty();
});

it('mounts the visits folder of the proxy settings, without parts that would leave the home directory', function () {
    $settings = app(ProxySettings::class);
    $settings->visits_directory = '/../proxy//visits/./';
    $settings->save();
    $lpod = fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'));

    $this->actingAs($this->owner)
        ->put(action([EnvironmentProxyController::class, 'update'], $this->environment), ['mode' => 'local', 'http_port' => 80, 'https_port' => 443])
        ->assertInertiaFlash('type', 'success');

    $lpod->assertRan(fn (array $arguments, ?string $input): bool => ($arguments[2] ?? null) === 'write'
        && str_contains((string) $input, "Volume=%h/proxy/visits:/var/log/pods-visits:rw,z\nDNSSearch=.\n\n[Service]\nExecStartPre=/usr/bin/env mkdir -p %h/proxy/visits\n"));
});

it('gives the proxy no DNS search domains, so a stopped container is a 502 rather than the host itself', function () {
    $lpod = fakeLpod()->respond('proxy settings --json', proxySettingsOfMode('wildcard'));

    $this->actingAs($this->owner)
        ->put(action([EnvironmentProxyController::class, 'update'], $this->environment), ['mode' => 'local', 'http_port' => 80, 'https_port' => 443])
        ->assertInertiaFlash('type', 'success');

    $lpod->assertRan(fn (array $arguments, ?string $input): bool => ($arguments[3] ?? null) === 'pods-proxy.container.d/pods-proxy.conf'
        && str_contains((string) $input, "\nDNSSearch=.\n"));
});
