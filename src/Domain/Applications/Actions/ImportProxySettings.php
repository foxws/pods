<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Environments\Models\Environment;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * Takes a host's proxy settings into Pods once: the ones lpod kept on its Caddyfile's # lpod-proxy:
 * line, as Pods 1.x and install.sh set them, or read from a hand-written Caddyfile as far as they can
 * be. After that, Pods keeps them. A host without a proxy has none, until the proxy is installed.
 */
class ImportProxySettings
{
    public function __construct(
        protected LpodClient $lpod,
    ) {}

    /**
     * Imports the host's proxy settings, unless Pods did already.
     *
     * @throws LpodException
     */
    public function once(Environment $environment): void
    {
        if ($environment->proxy_imported_at !== null) {
            return;
        }

        $settings = $this->lpod->proxySettings($environment);

        if ($settings->mode !== null && $environment->proxyConfiguration()->doesntExist()) {
            $environment->proxyConfiguration()->create([
                'mode' => $settings->mode,
                'email' => $settings->email,
                'domain' => $settings->domain,
                'dns_provider' => $settings->dns_provider,
                'resolvers' => $settings->resolvers,
                'http_port' => $settings->http_port ?? 80,
                'https_port' => $settings->mode === 'http' ? null : ($settings->https_port ?? 443),
                'image' => $settings->image,
                'managed' => $settings->managed,
            ]);
        }

        $environment->forceFill(['proxy_imported_at' => now()])->save();
    }
}
