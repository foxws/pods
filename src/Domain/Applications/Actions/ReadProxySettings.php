<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ProxySettingsData;
use Domain\Environments\Models\Environment;
use Domain\Secrets\DataObjects\SecretData;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * The proxy settings a host's settings page shows: the ones Pods keeps, after taking the host's in
 * once, with whether the proxy is installed and runs, whether the DNS token is on the host, and what
 * rootless Podman lets it publish. Those last ones still come from lpod's proxy settings.
 */
class ReadProxySettings
{
    public function __construct(
        protected LpodClient $lpod,
        protected ImportProxySettings $importProxySettings,
    ) {}

    /**
     * @throws LpodException
     */
    public function __invoke(Environment $environment): ProxySettingsData
    {
        $this->importProxySettings->once($environment);

        $configuration = $environment->proxyConfiguration()->first();
        $proxy = $this->lpod->proxyRoutes($environment);
        $host = $this->lpod->proxySettings($environment);

        $dnsToken = array_find(
            $this->lpod->secrets($environment),
            fn (SecretData $secret): bool => $secret->name === ProxySettingsData::DnsSecret && ! $secret->missing,
        ) !== null;

        return new ProxySettingsData(
            installed: $proxy->installed,
            running: $proxy->running,
            managed: $configuration->managed ?? false,
            mode: $configuration?->mode,
            email: $configuration?->email,
            domain: $configuration?->domain,
            dns_provider: $configuration?->dns_provider,
            resolvers: $configuration?->resolvers,
            image: $configuration?->image,
            http_port: $configuration?->http_port,
            https_port: $configuration?->https_port,
            dns_token: $dnsToken,
            rootless: $host->rootless,
            unprivileged_port_start: $host->unprivileged_port_start,
        );
    }
}
