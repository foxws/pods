<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ProxySettingsData;
use Domain\Environments\Models\ProxyConfiguration;

/**
 * The drop-in of the proxy's Quadlet with what its settings decide outside the Caddyfile: the ports it
 * publishes, its image, the scheme of the http mode, the DNS token, and the folder of the visits files,
 * which it mounts writable at /var/log/pods-visits and creates before it starts. It sorts after lpod's own
 * lpod-proxy.conf of a host from Pods 1.x, which lpod won't let Pods remove: for each list key that
 * file sets, an empty line resets it first, and Image= takes the last value anyway.
 */
class RenderProxyDropIn
{
    public const string Name = InstallProxy::Application.'.container.d/pods-proxy.conf';

    /**
     * lpod's drop-in from before Pods wrote one.
     */
    public const string LpodName = InstallProxy::Application.'.container.d/lpod-proxy.conf';

    public function __construct(
        protected ResolveVisitsFile $resolveVisitsFile,
    ) {}

    /**
     * @param  string|null  $lpodDropIn  the content of lpod's lpod-proxy.conf, when the host still has one
     */
    public function __invoke(ProxyConfiguration $proxy, ?string $lpodDropIn = null): string
    {
        $resets = $lpodDropIn === null ? [] : array_values(array_filter([
            'PublishPort=',
            preg_match('/^\s*Environment=/m', $lpodDropIn) === 1 ? 'Environment=' : null,
            preg_match('/^\s*Secret=/m', $lpodDropIn) === 1 ? 'Secret=' : null,
        ]));

        $visits = $this->resolveVisitsFile->directory();
        $image = $proxy->image ?? ($proxy->isWildcard() ? ProxySettingsData::DnsImage : ProxySettingsData::DefaultImage);

        $lines = [
            '# Written by Pods from the proxy settings of this host: its ports, image, DNS token and visits folder.',
            '[Container]',
            ...$resets,
            "PublishPort={$proxy->http_port}:80",
            ...($proxy->https_port !== null ? ["PublishPort={$proxy->https_port}:443", "PublishPort={$proxy->https_port}:443/udp"] : []),
            "Image={$image}",
            ...($proxy->mode === 'http' ? ['Environment=PROXY_SCHEME=http'] : []),
            ...($proxy->isWildcard() ? ['Secret='.ProxySettingsData::DnsSecret.',type=env,target='.ProxySettingsData::DnsEnvironment[(string) $proxy->dns_provider]] : []),
            "Volume=%h/{$visits}:".RenderProxySite::VisitsFolder.':rw,z',
            '',
            '[Service]',
            "ExecStartPre=/usr/bin/env mkdir -p %h/{$visits}",
        ];

        return implode("\n", $lines)."\n";
    }
}
