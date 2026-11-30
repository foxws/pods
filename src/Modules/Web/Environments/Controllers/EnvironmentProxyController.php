<?php

declare(strict_types=1);

namespace Modules\Web\Environments\Controllers;

use Domain\Applications\Actions\ConfigureProxy;
use Domain\Applications\Actions\DeliverRoutes;
use Domain\Applications\Actions\ImportRoutes;
use Domain\Applications\Actions\InstallProxy;
use Domain\Applications\Actions\ReadProxyCertificate;
use Domain\Applications\Exceptions\CannotConfigureProxyException;
use Domain\Environments\Models\Environment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;
use Modules\Web\Environments\Requests\ProxySettingsRequest;

class EnvironmentProxyController implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('auth'),
            new Middleware('verified'),
        ];
    }

    /**
     * Installs the Pods proxy, gives it its settings, which starts it on the right ports, then the
     * routes Pods keeps for the host's applications.
     */
    public function store(ProxySettingsRequest $request, Environment $environment, InstallProxy $installProxy, ConfigureProxy $configureProxy, ImportRoutes $importRoutes, DeliverRoutes $deliverRoutes, LpodClient $lpod): RedirectResponse
    {
        Gate::authorize('operate', $environment);

        try {
            $installProxy($environment);
        } catch (LpodException $exception) {
            toast(title: __('Proxy not installed'), description: $exception->getMessage(), type: 'error');

            return back();
        }

        $lpod->proxyChanged($environment);

        try {
            $backup = $configureProxy($environment, $request->settings(), $request->dnsToken());
        } catch (CannotConfigureProxyException|LpodException $exception) {
            toast(title: __('Proxy installed, but its settings weren\'t saved'), description: $exception->getMessage(), type: 'error');

            return back();
        }

        try {
            $importRoutes->once($environment);
            $deliverRoutes->all($environment);
        } catch (LpodException $exception) {
            toast(title: __('Proxy installed, but it didn\'t get the routes'), description: $exception->getMessage(), type: 'error');

            return back();
        }

        toast(title: __('Proxy installed'), description: $this->saved($backup, __('pods-proxy runs, with the routes of the applications.')));

        return back();
    }

    /**
     * Saves the proxy's settings, which Pods keeps and writes into its Caddyfile and drop-in, moving the
     * routes into or out of the wildcard site when the mode does.
     */
    public function update(ProxySettingsRequest $request, Environment $environment, ConfigureProxy $configureProxy): RedirectResponse
    {
        Gate::authorize('operate', $environment);

        try {
            $backup = $configureProxy($environment, $request->settings(), $request->dnsToken());
        } catch (CannotConfigureProxyException|LpodException $exception) {
            toast(title: __('Proxy settings not saved'), description: $exception->getMessage(), type: 'error');

            return back();
        }

        toast(title: __('Proxy settings saved'), description: $this->saved($backup, __('Pods wrote the Caddyfile and the drop-in of the proxy, and reloaded it.')));

        return back();
    }

    /**
     * Downloads the root certificate of the proxy's local certificate authority, for trusting it.
     */
    public function certificate(Environment $environment, ReadProxyCertificate $readProxyCertificate): Response|RedirectResponse
    {
        Gate::authorize('view', $environment);

        try {
            $certificate = $readProxyCertificate($environment);
        } catch (LpodException $exception) {
            toast(title: __('No certificate'), description: $exception->getMessage(), type: 'error');

            return back();
        }

        if ($certificate === null) {
            toast(title: __('No certificate yet'), description: __('Caddy makes its local certificate authority once the proxy runs in the local mode.'), type: 'error');

            return back();
        }

        return response($certificate, 200, [
            'Content-Type' => 'application/x-x509-ca-cert',
            'Content-Disposition' => 'attachment; filename="pods-proxy-'.Str::slug($environment->name).'.crt"',
        ]);
    }

    protected function saved(?string $backup, string $description): string
    {
        if ($backup === null) {
            return $description;
        }

        return $description.' '.__('Your own Caddyfile is kept as :backup.', ['backup' => $backup]);
    }
}
