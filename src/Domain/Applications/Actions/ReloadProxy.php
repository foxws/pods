<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Environments\Models\Environment;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * Has the running proxy load its Caddyfile and sites again, without dropping open connections: caddy
 * reload in its container, as lpod 1.x did. Not systemctl reload (APP reload), which needs ReloadCmd= in
 * the proxy's Quadlet, and a proxy installed before Pods 2.0 doesn't have it.
 */
class ReloadProxy
{
    public function __construct(
        protected LpodClient $lpod,
    ) {}

    /**
     * @throws LpodException
     */
    public function __invoke(Environment $environment): void
    {
        $result = $this->lpod->exec($environment, InstallProxy::Container, ['caddy', 'reload', '--config', ConfigureProxy::Caddyfile], timeout: 60);

        if (! $result->successful()) {
            throw LpodException::proxyNotReloaded($result->plainStderr() ?: $result->plainStdout());
        }
    }
}
