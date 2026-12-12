<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ProxySettingsData;
use Domain\Environments\Models\ProxyConfiguration;

/**
 * The drop-in of the proxy's Quadlet with what its settings decide outside the Caddyfile: the ports it
 * publishes, its image, the scheme of the http mode, the DNS token, and the folder of the visits files,
 * which it mounts writable at /var/log/pods-visits and creates before it starts.
 *
 * It also gives the proxy no DNS search domains (DNSSearch=.). Podman's DNS answers a running container's
 * name itself, but forwards a missing one to the host's resolver, which appends the host's search domain:
 * with a wildcard DNS record there, a stopped application's systemd-hello resolves to the host itself, and
 * Caddy proxies to its own HTTP-to-HTTPS redirect, so the browser loops. Without search domains, it's a 502.
 *
 * Pods owns the proxy's PublishPort=, Environment= and Secret=, which its Quadlet doesn't set, so the
 * drop-in always resets them with an empty line first (Quadlet clears a list key's earlier values on
 * one). That cancels what an older drop-in gave them, such as lpod's lpod-proxy.conf of a host from
 * Pods 1.x: it's in the top-level pods-proxy.container.d folder, which lpod pods-proxy files doesn't
 * list and Pods can't remove, but Quadlet still reads it, before pods-proxy.conf. Image= takes the last
 * value anyway.
 */
class RenderProxyDropIn
{
    public const string Name = InstallProxy::Application.'.container.d/pods-proxy.conf';

    /**
     * The list keys Pods owns, reset at the top of its drop-in.
     *
     * @var list<string>
     */
    public const array Resets = ['PublishPort=', 'Environment=', 'Secret='];

    public function __construct(
        protected ResolveVisitsFile $resolveVisitsFile,
    ) {}

    public function __invoke(ProxyConfiguration $proxy): string
    {
        $visits = $this->resolveVisitsFile->directory();
        $image = $proxy->image ?? ProxySettingsData::defaultImage();

        $lines = [
            '# Written by Pods from the proxy settings of this host: its ports, image, DNS token and visits folder.',
            '[Container]',
            ...self::Resets,
            "PublishPort={$proxy->http_port}:80",
            ...($proxy->https_port !== null ? ["PublishPort={$proxy->https_port}:443", "PublishPort={$proxy->https_port}:443/udp"] : []),
            "Image={$image}",
            ...($proxy->mode === 'http' ? ['Environment=PROXY_SCHEME=http'] : []),
            ...($proxy->isWildcard() ? ['Secret='.ProxySettingsData::DnsSecret.',type=env,target='.ProxySettingsData::DnsEnvironment[(string) $proxy->dns_provider]] : []),
            "Volume=%h/{$visits}:".RenderProxySite::VisitsFolder.':rw,z',
            'DNSSearch=.',
            '',
            '[Service]',
            "ExecStartPre=/usr/bin/env mkdir -p %h/{$visits}",
        ];

        return implode("\n", $lines)."\n";
    }
}
