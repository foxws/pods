<?php

declare(strict_types=1);

namespace Modules\Web\Applications\Controllers;

use Domain\Applications\Actions\DeliverRoutes;
use Domain\Applications\Actions\RemoveDropIn;
use Domain\Applications\Actions\ResolveSleepingUnits;
use Domain\Applications\Actions\WriteDropIn;
use Domain\Applications\Exceptions\CannotSleepApplicationException;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\Support\UnitFile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Gate;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;
use Modules\Web\Applications\Requests\DropInRequest;
use Modules\Web\Applications\Requests\WriteDropInRequest;
use Modules\Web\Environments\Concerns\WritesToHost;

class ApplicationDropInController implements HasMiddleware
{
    use WritesToHost;

    public static function middleware(): array
    {
        return [
            new Middleware('auth'),
            new Middleware('verified'),
        ];
    }

    /**
     * Adds or replaces a drop-in, and restarts the application when asked, so it applies. One that opts
     * a container or a pod in to Sablier is refused while suspend stops that container or one in the pod.
     */
    public function update(WriteDropInRequest $request, Environment $environment, string $application, WriteDropIn $writeDropIn, DeliverRoutes $deliverRoutes, LpodClient $lpod): RedirectResponse
    {
        Gate::authorize('operate', $environment);

        $name = $request->string('name')->toString();
        $content = $request->string('content')->toString();

        try {
            if (ResolveSleepingUnits::optsIn($content)) {
                $quadlet = UnitFile::quadletOf($name);
                $containers = str_ends_with($quadlet, '.pod')
                    ? ResolveSleepingUnits::podContainers($lpod->files($environment, $application), [substr($quadlet, 0, -strlen('.pod'))])
                    : [preg_replace('/\.container$/', '', $quadlet)];
                $suspended = array_values(array_intersect($containers, $lpod->suspend($environment, $application)->settings->containers ?? []));

                if ($suspended !== []) {
                    throw CannotSleepApplicationException::suspended(implode(', ', $suspended));
                }
            }
        } catch (CannotSleepApplicationException|LpodException $exception) {
            toast(title: __(':name not saved', ['name' => $name]), description: $exception->getMessage(), type: 'error');

            return back();
        }

        $written = $this->toHost(
            fn () => $writeDropIn($environment, $application, $name, $content),
            success: __(':name saved', ['name' => $name]),
            description: __(':application picks it up when it restarts.', ['application' => $application]),
            failure: __(':name not saved', ['name' => $name]),
        );

        if ($written && $request->boolean('restart')) {
            $this->restart($lpod, $environment, $application, $name, __(':name saved', ['name' => $name]));
        }

        if ($written) {
            $this->deliverRoutes($deliverRoutes, $environment, $application, $name);
        }

        return back();
    }

    /**
     * Removes a drop-in, and restarts the application when asked, so its units run without it.
     */
    public function destroy(DropInRequest $request, Environment $environment, string $application, RemoveDropIn $removeDropIn, DeliverRoutes $deliverRoutes, LpodClient $lpod): RedirectResponse
    {
        Gate::authorize('operate', $environment);

        $name = $request->string('name')->toString();

        $removed = $this->toHost(
            fn () => $removeDropIn($environment, $application, $name),
            success: __(':name removed', ['name' => $name]),
            description: __(':application runs without it once it restarts.', ['application' => $application]),
            failure: __(':name not removed', ['name' => $name]),
        );

        if ($removed && $request->boolean('restart')) {
            $this->restart($lpod, $environment, $application, $name, __(':name removed', ['name' => $name]));
        }

        if ($removed) {
            $this->deliverRoutes($deliverRoutes, $environment, $application, $name);
        }

        return back();
    }

    /**
     * Gives the proxy the application's routes again, since a drop-in can opt its units in to Sablier or
     * out of it ([X-Sablier] Enable=true). Sites that stay the same aren't written or reloaded.
     */
    protected function deliverRoutes(DeliverRoutes $deliverRoutes, Environment $environment, string $application, string $name): void
    {
        $routes = $environment->applicationRoutes()->of($application)->ordered()->get()->toRouteData();

        if ($routes === []) {
            return;
        }

        try {
            $deliverRoutes($environment, [$application => $routes]);
        } catch (LpodException $exception) {
            report($exception);

            toast(__(':name changed, but the proxy kept :application\'s old routes', ['name' => $name, 'application' => $application]), $exception->getMessage(), 'warning');
        }
    }

    /**
     * The change is made by now, so a failed restart says so rather than that it wasn't.
     */
    protected function restart(LpodClient $lpod, Environment $environment, string $application, string $name, string $success): void
    {
        $this->toHost(
            fn () => $lpod->restart($environment, $application),
            success: $success,
            description: __('systemd is restarting :application.', ['application' => $application]),
            failure: __(':name changed, but :application didn\'t restart', ['name' => $name, 'application' => $application]),
        );
    }
}
