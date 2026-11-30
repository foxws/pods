<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ProxyRoutesData;
use Domain\Applications\DataObjects\ProxySettingsData;
use Domain\Applications\DataObjects\QuadletFileData;
use Domain\Applications\Exceptions\CannotConfigureProxyException;
use Domain\Environments\Models\Environment;
use Domain\Environments\Models\ProxyConfiguration;
use Domain\Secrets\DataObjects\SecretData;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;
use SensitiveParameter;

/**
 * Gives the Pods proxy its settings, through lpod's generic commands only, then keeps them:
 *
 * - the DNS token, when one is given, goes into a Podman secret (secret create --stdin);
 * - the drop-in with the ports, image, scheme and secret (APP files write pods-proxy.container.d/pods-proxy.conf);
 * - the root Caddyfile (container exec), which caddy validate checks in the proxy's container before it
 *   replaces the old one, keeping a hand-written one next to it;
 * - the routes, again, when the mode moves them into or out of the wildcard site.
 *
 * The order follows the image: only the wildcard mode's has the DNS plugin, so into that mode the proxy
 * restarts on its new image before the Caddyfile is checked there, and out of it the Caddyfile is checked
 * first, in the container that still has the plugin. Without a proxy on the host, Pods only keeps them.
 */
class ConfigureProxy
{
    /**
     * Validates the Caddyfile on stdin next to the current one, keeps a hand-written one as
     * Caddyfile.DATE.backup, then moves it into place. It prints the backup's name, if any.
     */
    protected const string WriteCaddyfile = <<<'SH'
        set -e
        cd /etc/caddy
        cat > .Caddyfile.pods
        if ! caddy validate --config .Caddyfile.pods --adapter caddyfile > /dev/null 2> .Caddyfile.pods.err; then
            cat .Caddyfile.pods.err >&2
            rm -f .Caddyfile.pods .Caddyfile.pods.err
            exit 1
        fi
        rm -f .Caddyfile.pods.err
        backup=
        if [ -f Caddyfile ] && ! grep -q -e '^# Written by Pods' -e '^# lpod-proxy:' Caddyfile; then
            backup="Caddyfile.$(date -u +%Y%m%d%H%M%S).backup"
            cp -p Caddyfile "$backup"
        fi
        mv -f .Caddyfile.pods Caddyfile
        printf '%s' "$backup"
        SH;

    public function __construct(
        protected LpodClient $lpod,
        protected ImportProxySettings $importProxySettings,
        protected DeliverRoutes $deliverRoutes,
        protected RenderProxyCaddyfile $renderProxyCaddyfile,
        protected RenderProxyDropIn $renderProxyDropIn,
    ) {}

    /**
     * @param  array{mode: string, email: ?string, domain: ?string, dns_provider: ?string, resolvers: ?string, http_port: int, https_port: ?int, image: ?string}  $settings
     * @param  string|null  $dnsToken  a new token for the DNS challenge, or null to keep the host's
     * @return string|null where a hand-written Caddyfile it replaced is kept
     *
     * @throws CannotConfigureProxyException
     * @throws LpodException
     */
    public function __invoke(Environment $environment, array $settings, #[SensitiveParameter] ?string $dnsToken = null): ?string
    {
        $this->importProxySettings->once($environment);

        $configuration = $environment->proxyConfiguration()->firstOrNew();
        $configuration->fill([...$settings, 'managed' => true]);

        $this->storeDnsToken($environment, $configuration, $dnsToken);

        $proxy = $this->lpod->proxyRoutes($environment);
        $backup = $proxy->installed ? $this->apply($environment, $configuration, $proxy) : null;

        $configuration->save();
        $this->lpod->proxyChanged($environment);

        return $backup;
    }

    /**
     * Gives the proxy its settings, such as when it's just installed and doesn't run yet.
     *
     * @throws LpodException
     */
    public function apply(Environment $environment, ProxyConfiguration $configuration, ?ProxyRoutesData $proxy = null): ?string
    {
        $proxy ??= $this->lpod->proxyRoutes($environment);
        $layout = $configuration->isWildcard() ? RenderProxySite::HandlersLayout : RenderProxySite::SitesLayout;

        $files = $this->lpod->files($environment, InstallProxy::Application);
        $dropIn = ($this->renderProxyDropIn)($configuration, $this->fileIn($files, RenderProxyDropIn::LpodName));
        $dropInChanged = $this->fileIn($files, RenderProxyDropIn::Name) !== $dropIn;

        if ($configuration->isWildcard()) {
            $this->writeDropIn($environment, $dropIn, $dropInChanged);
            $this->run($environment, $proxy->running, restart: $dropInChanged);

            if ($proxy->layout !== $layout) {
                $this->deliverRoutes->all($environment, $layout, reload: false);
            }

            $backup = $this->writeCaddyfile($environment, $configuration);
            $this->lpod->reload($environment, InstallProxy::Application);

            return $backup;
        }

        $this->run($environment, $proxy->running, restart: false);

        if ($proxy->layout !== $layout) {
            $this->deliverRoutes->all($environment, $layout, reload: false);
        }

        $backup = $this->writeCaddyfile($environment, $configuration);
        $this->writeDropIn($environment, $dropIn, $dropInChanged);

        if ($dropInChanged) {
            $this->lpod->restartAndWait($environment, InstallProxy::Application);
        } else {
            $this->lpod->reload($environment, InstallProxy::Application);
        }

        return $backup;
    }

    /**
     * @throws CannotConfigureProxyException
     */
    protected function storeDnsToken(Environment $environment, ProxyConfiguration $configuration, #[SensitiveParameter] ?string $dnsToken): void
    {
        if (! $configuration->isWildcard()) {
            return;
        }

        if ($dnsToken !== null) {
            $this->lpod->createSecret($environment, ProxySettingsData::DnsSecret, 'file', $dnsToken, replace: true);

            return;
        }

        $stored = array_find(
            $this->lpod->secrets($environment),
            fn (SecretData $secret): bool => $secret->name === ProxySettingsData::DnsSecret && ! $secret->missing,
        );

        if ($stored === null) {
            throw CannotConfigureProxyException::dnsTokenMissing((string) $configuration->dns_provider);
        }
    }

    /**
     * Starts a stopped proxy, or restarts a running one when asked, waiting for systemd either way.
     */
    protected function run(Environment $environment, bool $running, bool $restart): void
    {
        if (! $running) {
            $this->lpod->startAndWait($environment, InstallProxy::Application);
        } elseif ($restart) {
            $this->lpod->restartAndWait($environment, InstallProxy::Application);
        }
    }

    protected function writeDropIn(Environment $environment, string $dropIn, bool $changed): void
    {
        if ($changed) {
            $this->lpod->writeFile($environment, InstallProxy::Application, RenderProxyDropIn::Name, $dropIn);
        }
    }

    /**
     * @param  list<QuadletFileData>  $files
     */
    protected function fileIn(array $files, string $name): ?string
    {
        return array_find(
            $files,
            fn (QuadletFileData $file): bool => $file->name === $name,
        )?->content;
    }

    /**
     * @throws LpodException
     */
    protected function writeCaddyfile(Environment $environment, ProxyConfiguration $configuration): ?string
    {
        $result = $this->lpod->exec(
            $environment,
            InstallProxy::Container,
            ['sh', '-c', self::WriteCaddyfile],
            input: ($this->renderProxyCaddyfile)($configuration),
            timeout: 60,
        );

        if (! $result->successful()) {
            throw LpodException::caddyfileInvalid($result->stderr);
        }

        $backup = trim($result->stdout);

        return $backup !== '' ? "~/.config/pods-proxy/{$backup}" : null;
    }
}
