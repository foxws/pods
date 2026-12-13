<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ProxyRoutesData;
use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Applications\DataObjects\SablierData;
use Domain\Containers\DataObjects\HostContainerData;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\Support\UnitFile;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * Finds the Sablier the proxy can send routes through, from what runs on the host, whether Pods installed
 * it or not: a running container of the sablierapp/sablier image from a Quadlet with a network, which
 * the proxy joins to reach it by its container name. The proxy also needs the Caddy plugin. A running
 * proxy says whether it has it (caddy list-modules); a stopped one is trusted to when it runs Pods' image.
 */
class FindSablier
{
    /**
     * The Caddy module of the Sablier plugin.
     */
    public const string Module = 'http.handlers.sablier';

    /**
     * The Sablier image, from any registry, at any tag or digest.
     */
    public const string ImagePattern = '#(^|/)sablierapp/sablier([:@]|$)#';

    public function __construct(
        protected LpodClient $lpod,
    ) {}

    /**
     * @param  string|null  $without  an application whose Sablier doesn't count, as it's about to be removed
     *
     * @throws LpodException
     */
    public function __invoke(Environment $environment, ProxyRoutesData $proxy, ?string $without = null): ?SablierData
    {
        $container = $this->container($environment, $without);

        if ($container === null || ! $this->proxyHasPlugin($environment, $proxy)) {
            return null;
        }

        $files = array_map(
            fn (QuadletFileData $file): array => ['name' => $file->name, 'content' => $file->content],
            $this->lpod->files($environment, (string) $container->application),
        );

        $network = UnitFile::effectiveValue($files, (string) $container->quadlet, 'Container', 'Network');

        if ($network === null || $network === '' || in_array($network, ['host', 'none', 'pasta', 'slirp4netns'], true)) {
            return null;
        }

        return new SablierData(url: "http://{$container->name}:".SablierData::Port, network: $network);
    }

    /**
     * Sablier's running container from a Quadlet, but for one of the application about to be removed.
     *
     * @throws LpodException
     */
    public function container(Environment $environment, ?string $without = null): ?HostContainerData
    {
        return array_find(
            $this->lpod->containers($environment),
            fn (HostContainerData $container): bool => $container->state === 'running'
                && $container->application !== null
                && $container->application !== $without
                && $container->quadlet !== null
                && preg_match(self::ImagePattern, (string) $container->image) === 1,
        );
    }

    /**
     * @throws LpodException
     */
    protected function proxyHasPlugin(Environment $environment, ProxyRoutesData $proxy): bool
    {
        if (! $proxy->running) {
            return $environment->proxyConfiguration?->image === null;
        }

        $modules = $this->lpod->exec($environment, InstallProxy::Container, ['caddy', 'list-modules'], timeout: 60);

        return $modules->successful() && preg_match('/^'.preg_quote(self::Module, '/').'$/m', $modules->plainStdout()) === 1;
    }
}
