<?php

declare(strict_types=1);

namespace Modules\Web\Applications\Controllers;

use Domain\Applications\Actions\ConfigureProxy;
use Domain\Applications\Actions\ResolveSleepingUnits;
use Domain\Applications\Actions\ResolveVisitsFile;
use Domain\Applications\Exceptions\CannotSuspendApplicationException;
use Domain\Environments\Models\Environment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Gate;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;
use Modules\Web\Applications\Requests\UpdateApplicationSuspendRequest;
use Modules\Web\Environments\Concerns\WritesToHost;

class ApplicationSuspendController implements HasMiddleware
{
    use WritesToHost;

    public static function middleware(): array
    {
        return [
            new Middleware('auth'),
            new Middleware('verified'),
        ];
    }

    public function update(UpdateApplicationSuspendRequest $request, Environment $environment, string $application, LpodClient $lpod, ResolveVisitsFile $resolveVisitsFile, ConfigureProxy $configureProxy): RedirectResponse
    {
        try {
            $settings = $request->settings($resolveVisitsFile->orFail($environment, $application));

            $sleeping = array_values(array_intersect($settings->containers, ResolveSleepingUnits::quadlets($lpod->files($environment, $application))));

            if ($sleeping !== []) {
                throw CannotSuspendApplicationException::sleepsWithSablier($sleeping);
            }
        } catch (CannotSuspendApplicationException|LpodException $exception) {
            toast(title: __('Background work not paused'), description: $exception->getMessage(), type: 'error');

            return back();
        }

        $this->toHost(
            function () use ($environment, $application, $settings, $lpod, $configureProxy): void {
                $configureProxy->ensureDropIn($environment);
                $lpod->enableSuspend($environment, $application, $settings);
            },
            success: __(':application pauses its background work when quiet', ['application' => $application]),
            description: __(':containers pause after :after without a visit, and start again on the next one.', [
                'containers' => implode(', ', $settings->containers),
                'after' => $settings->after,
            ]),
            failure: __('Background work not paused'),
        );

        return back();
    }

    public function destroy(Environment $environment, string $application, LpodClient $lpod): RedirectResponse
    {
        Gate::authorize('operate', $environment);

        $this->toHost(
            fn () => $lpod->disableSuspend($environment, $application),
            success: __(':application keeps its background work running', ['application' => $application]),
            description: __('What was paused starts again, and suspend\'s units are gone.'),
            failure: __('Background work still pauses'),
        );

        return back();
    }
}
