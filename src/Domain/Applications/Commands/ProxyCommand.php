<?php

declare(strict_types=1);

namespace Domain\Applications\Commands;

use Domain\Applications\Actions\ConfigureProxy;
use Domain\Applications\Actions\DeliverRoutes;
use Domain\Applications\Actions\ImportProxySettings;
use Domain\Applications\Actions\ImportRoutes;
use Domain\Applications\Actions\InstallProxy;
use Domain\Applications\Actions\ReadProxy;
use Domain\Applications\Actions\SetApplicationRoutes;
use Domain\Applications\DataObjects\RouteData;
use Domain\Applications\Enums\UnitStatus;
use Domain\Applications\Exceptions\CannotConfigureProxyException;
use Domain\Environments\Models\Environment;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Facades\Validator;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;

/**
 * Sets up the Pods proxy on the local host, as install.sh --proxy --host does: the same steps as the
 * Proxy section of a host's settings and the Routes card, so it keeps what was set in Pods since. An
 * installed proxy keeps its settings, and Pods keeps its routes; only what's missing is set up. The
 * wildcard mode needs a DNS token, which belongs in Pods, not on a command line.
 */
class ProxyCommand extends Command implements Isolatable
{
    /**
     * The application Pods itself is installed as, and where its route goes.
     */
    public const string PodsApplication = 'pods';

    public const string PodsUpstream = 'systemd-pods:8000';

    /**
     * @var string
     */
    protected $signature = 'pods:proxy
        {--mode=letsencrypt : How the proxy gets certificates: letsencrypt, local, or http behind another proxy}
        {--email= : The email address for Let\'s Encrypt}
        {--http-port=80 : The host port of HTTP}
        {--https-port=443 : The host port of HTTPS, but in the http mode}
        {--host= : The hostname Pods is reached at, routed to Pods when it has no routes yet}';

    /**
     * @var string
     */
    protected $description = 'Install and set up the Pods proxy on the local host, keeping what was set in Pods';

    public function handle(
        LpodClient $lpod,
        InstallProxy $installProxy,
        ImportProxySettings $importProxySettings,
        ConfigureProxy $configureProxy,
        ImportRoutes $importRoutes,
        SetApplicationRoutes $setApplicationRoutes,
        DeliverRoutes $deliverRoutes,
        ReadProxy $readProxy,
    ): int {
        $environment = Environment::query()->local()->first();

        if ($environment === null) {
            error('The local environment isn\'t registered yet: run pods:install first.');

            return self::FAILURE;
        }

        $validator = Validator::make([
            'mode' => $this->option('mode'),
            'email' => $this->option('email'),
            'http_port' => $this->option('http-port'),
            'https_port' => $this->option('https-port'),
            'host' => $this->option('host'),
        ], [
            'mode' => ['required', 'in:letsencrypt,local,http'],
            'email' => ['nullable', 'email', 'max:254'],
            'http_port' => ['required', 'integer', 'between:1,65535'],
            'https_port' => ['exclude_if:mode,http', 'required', 'integer', 'between:1,65535', 'different:http_port'],
            'host' => ['nullable', 'string', 'regex:'.RouteData::HostPattern],
        ]);

        if ($validator->fails()) {
            error($validator->errors()->first());

            return self::FAILURE;
        }

        $mode = (string) $this->option('mode');
        $host = $this->option('host');

        try {
            if ($readProxy->status($environment) === null) {
                info('Installing the Pods proxy...');

                $installProxy($environment);
                $lpod->proxyChanged($environment);
            }

            $importProxySettings->once($environment);

            if ($environment->proxyConfiguration()->exists()) {
                info('The proxy keeps the settings it has. Change them in the host\'s settings in Pods.');
            } else {
                info('Setting up the proxy...');

                $configureProxy($environment, [
                    'mode' => $mode,
                    'email' => $this->option('email') ?: null,
                    'domain' => null,
                    'dns_provider' => null,
                    'resolvers' => null,
                    'http_port' => (int) $this->option('http-port'),
                    'https_port' => $mode === 'http' ? null : (int) $this->option('https-port'),
                    'image' => null,
                ]);
            }

            $importRoutes->once($environment);

            if (is_string($host) && $host !== '' && $environment->applicationRoutes()->of(self::PodsApplication)->doesntExist()) {
                info("Routing {$host} to Pods...");

                $setApplicationRoutes($environment, self::PodsApplication, RouteData::forLpod([
                    ['role' => 'app', 'host' => $host, 'upstream' => self::PodsUpstream, 'main' => true],
                ]));
            }

            if ($readProxy->status($environment) !== UnitStatus::Running) {
                $lpod->startAndWait($environment, InstallProxy::Application);
            }

            $deliverRoutes->all($environment);
        } catch (CannotConfigureProxyException|LpodException $exception) {
            error($exception->getMessage());

            return self::FAILURE;
        }

        info('The Pods proxy runs, with the routes Pods keeps.');

        return self::SUCCESS;
    }
}
