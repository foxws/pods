<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ProxySettingsData;
use Domain\Applications\Enums\UnitStatus;
use Domain\Environments\Models\Environment;
use Domain\Secrets\DataObjects\SecretData;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * The proxy settings a host's settings page shows: the ones Pods keeps, after taking the host's in
 * once, with whether the proxy is installed and runs, whether the DNS token is on the host, and what
 * rootless Podman lets it publish. That comes from the host's facts, lpod's version --json as Pods
 * last verified the host (lpod 4.4.0 reports the port), so the page doesn't ask lpod's proxy settings,
 * which contract 2 drops (foxws/pods#184). A host Pods hasn't verified yet counts as rootless with
 * no known port, so the page warns about nothing.
 */
class ReadProxySettings
{
    public function __construct(
        protected LpodClient $lpod,
        protected ImportProxySettings $importProxySettings,
        protected ReadProxy $readProxy,
    ) {}

    /**
     * @throws LpodException
     */
    public function __invoke(Environment $environment): ProxySettingsData
    {
        $this->importProxySettings->once($environment);

        $configuration = $environment->proxyConfiguration()->first();
        $status = $this->readProxy->status($environment);
        $facts = $environment->facts ?? [];

        $dnsToken = array_find(
            $this->lpod->secrets($environment),
            fn (SecretData $secret): bool => $secret->name === ProxySettingsData::DnsSecret && ! $secret->missing,
        ) !== null;

        return new ProxySettingsData(
            installed: $status !== null,
            running: $status === UnitStatus::Running,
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
            rootless: ($facts['scope'] ?? 'rootless') === 'rootless',
            unprivileged_port_start: is_numeric($facts['unprivileged_port_start'] ?? null) ? (int) $facts['unprivileged_port_start'] : null,
        );
    }
}
