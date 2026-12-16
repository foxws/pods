<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\Enums\UnitStatus;
use Domain\Environments\Models\Environment;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * The root certificate (PEM) of the proxy's local certificate authority, which browsers trust once
 * it's installed: Caddy makes it in its data volume the first time it runs in the local mode. It's
 * null until then, or while the proxy isn't running.
 */
class ReadProxyCertificate
{
    public const string Path = '/data/caddy/pki/authorities/local/root.crt';

    public function __construct(
        protected LpodClient $lpod,
        protected ReadProxy $readProxy,
    ) {}

    /**
     * @throws LpodException
     */
    public function __invoke(Environment $environment): ?string
    {
        if ($this->readProxy->status($environment) !== UnitStatus::Running) {
            return null;
        }

        $result = $this->lpod->exec($environment, InstallProxy::Container, ['cat', self::Path], timeout: 30);

        if (! $result->successful() || ! str_contains($result->stdout, '-----BEGIN CERTIFICATE-----')) {
            return null;
        }

        return rtrim($result->stdout)."\n";
    }
}
