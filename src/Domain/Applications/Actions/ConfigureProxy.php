<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\ProxyData;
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
 * - the root Caddyfile, written next to the old one on the host (APP mount write, through the proxy's
 *   read-only /etc/caddy), checked with caddy validate in the proxy's container (the one container
 *   exec), then moved into place (APP mount rename), after keeping a hand-written one next to it;
 * - the routes, again, when the mode moves them into or out of the wildcard site.
 *
 * The order follows the image, since the one the proxy runs may lack the DNS plugin: a custom one, or
 * caddy:2 on a host whose drop-in Pods wrote before every mode ran ghcr.io/foxws/pods-proxy. So into the
 * wildcard mode the proxy restarts on its new image before the Caddyfile is checked there, and out of it
 * the Caddyfile is checked first, in the container that still runs. Without a proxy on the host, Pods
 * only keeps them.
 */
class ConfigureProxy
{
    /**
     * The proxy's root Caddyfile, as its container sees it, and where a new one is checked first: next
     * to it, so its imports (sites/*.Caddyfile, sites/*.caddy) resolve as they will.
     */
    public const string Caddyfile = '/etc/caddy/Caddyfile';

    public const string NewCaddyfile = '/etc/caddy/.Caddyfile.pods';

    public function __construct(
        protected LpodClient $lpod,
        protected ImportProxySettings $importProxySettings,
        protected DeliverRoutes $deliverRoutes,
        protected RenderProxyCaddyfile $renderProxyCaddyfile,
        protected RenderProxyDropIn $renderProxyDropIn,
        protected ReloadProxy $reloadProxy,
        protected ReadProxy $readProxy,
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

        $proxy = ($this->readProxy)($environment);
        $backup = $proxy->installed ? $this->apply($environment, $configuration, $proxy) : null;

        $configuration->save();
        $this->lpod->proxyChanged($environment);

        return $backup;
    }

    /**
     * Writes the proxy's drop-in when the host's isn't what its settings give, and restarts a running proxy
     * to pick it up. A proxy from Pods 1.x has none until its settings are saved, so it doesn't mount the
     * visits folder: Caddy then logs visits inside its container, and nothing suspend paused wakes.
     *
     * @return bool whether it wrote the drop-in
     *
     * @throws LpodException
     */
    public function ensureDropIn(Environment $environment): bool
    {
        $this->importProxySettings->once($environment);

        $configuration = $environment->proxyConfiguration()->first();

        if ($configuration === null) {
            return false;
        }

        $proxy = ($this->readProxy)($environment);

        if (! $proxy->installed) {
            return false;
        }

        $files = $this->lpod->files($environment, InstallProxy::Application);
        $dropIn = ($this->renderProxyDropIn)($configuration);

        if ($this->fileIn($files, RenderProxyDropIn::Name) === $dropIn) {
            return false;
        }

        $this->writeDropIn($environment, $dropIn, changed: true);

        if ($proxy->running) {
            $this->lpod->restartAndWait($environment, InstallProxy::Application);
        }

        $this->lpod->proxyChanged($environment);

        return true;
    }

    /**
     * Gives the proxy its settings, such as when it's just installed and doesn't run yet.
     *
     * @throws LpodException
     */
    public function apply(Environment $environment, ProxyConfiguration $configuration, ?ProxyData $proxy = null): ?string
    {
        $proxy ??= ($this->readProxy)($environment);
        $layout = $configuration->isWildcard() ? RenderProxySite::HandlersLayout : RenderProxySite::SitesLayout;

        $files = $this->lpod->files($environment, InstallProxy::Application);
        $dropIn = ($this->renderProxyDropIn)($configuration);
        $dropInChanged = $this->fileIn($files, RenderProxyDropIn::Name) !== $dropIn;

        if ($configuration->isWildcard()) {
            $this->writeDropIn($environment, $dropIn, $dropInChanged);
            $this->run($environment, $proxy->running, restart: $dropInChanged);

            if ($proxy->layout !== $layout) {
                $this->deliverRoutes->all($environment, $layout, reload: false);
            }

            $backup = $this->writeCaddyfile($environment, $configuration);
            ($this->reloadProxy)($environment);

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
            ($this->reloadProxy)($environment);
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
        $proxy = InstallProxy::Application;

        $this->lpod->writeMountedFile($environment, $proxy, self::NewCaddyfile, ($this->renderProxyCaddyfile)($configuration));

        $validation = $this->lpod->exec($environment, InstallProxy::Container, ['caddy', 'validate', '--config', self::NewCaddyfile, '--adapter', 'caddyfile'], timeout: 60);

        if (! $validation->successful()) {
            $this->lpod->removeMountedFiles($environment, $proxy, [self::NewCaddyfile]);

            throw LpodException::caddyfileInvalid($validation->plainStderr() ?: $validation->plainStdout());
        }

        $current = $this->lpod->readMountedFile($environment, $proxy, self::Caddyfile);
        $backup = null;

        // One neither Pods nor lpod wrote is kept next to it...
        if ($current !== null && preg_match('/^# (Written by Pods|lpod-proxy:)/m', $current->content) !== 1) {
            $backup = self::Caddyfile.'.'.now()->utc()->format('YmdHis').'.backup';
            $this->lpod->writeMountedFile($environment, $proxy, $backup, $current->content);
        }

        $this->lpod->renameMountedFile($environment, $proxy, self::NewCaddyfile, self::Caddyfile);

        return $backup !== null ? '~/.config/pods-proxy/'.basename($backup) : null;
    }
}
