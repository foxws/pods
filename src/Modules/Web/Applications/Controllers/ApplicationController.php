<?php

declare(strict_types=1);

namespace Modules\Web\Applications\Controllers;

use Domain\Applications\Actions\ListApplicationUpdates;
use Domain\Applications\Actions\MarkSleepingApplications;
use Domain\Applications\Actions\QueueApplicationRemoval;
use Domain\Applications\Actions\ReadProxy;
use Domain\Applications\DataObjects\ApplicationTaskData;
use Domain\Catalog\Actions\ListCatalog;
use Domain\Environments\DataObjects\EnvironmentData;
use Domain\Environments\Models\Environment;
use Domain\Users\DataObjects\PinData;
use Domain\Users\Enums\PinType;
use Domain\Users\Models\User;
use Foundation\Settings\ProxySettings;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Integrations\Lpod\LpodClient;
use Modules\Web\Applications\Props\ApplicationShowProps;
use Modules\Web\Applications\Requests\DestroyApplicationRequest;
use Modules\Web\Environments\Concerns\ReadsFromHost;

class ApplicationController implements HasMiddleware
{
    use ReadsFromHost;

    public static function middleware(): array
    {
        return [
            new Middleware('auth'),
            new Middleware('verified'),
        ];
    }

    public function index(Request $request, Environment $environment, LpodClient $lpod, ListApplicationUpdates $listApplicationUpdates, MarkSleepingApplications $markSleepingApplications): Response
    {
        Gate::authorize('view', $environment);

        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Applications/ApplicationIndex', [
            'environment' => EnvironmentData::fromModel($environment),
            'pinned' => PinData::collect($user->pins()->ofType(PinType::Application)->on($environment)->orderBy('name')->get()),
            'applications' => $this->deferFromHost(fn (): array => $markSleepingApplications($environment, $lpod->applications($environment)), live: $this->changesTo($environment, 'apps')),
            'host' => $this->deferFromHost(fn () => $lpod->host($environment), live: $this->changesTo($environment, 'host')),
            'images' => $this->deferFromHost(fn (): array => $lpod->images($environment), 'images'),
            'updates' => $this->deferFromHost(fn (): array => $listApplicationUpdates->forEnvironment($environment), 'updates'),
        ]);
    }

    public function show(Environment $environment, string $application, ApplicationShowProps $props): Response
    {
        Gate::authorize('view', $environment);

        return Inertia::render('Applications/ApplicationShow', $props->for($environment, $application));
    }

    public function create(Environment $environment, LpodClient $lpod, ListCatalog $listCatalog, ReadProxy $readProxy, ProxySettings $proxySettings): Response
    {
        Gate::authorize('operate', $environment);

        return Inertia::render('Applications/ApplicationCreate', [
            'environment' => EnvironmentData::fromModel($environment),
            'catalog' => $this->deferFromHost(fn () => $listCatalog($environment), 'catalog'),
            'proxy' => $this->deferFromHost(fn () => $readProxy($environment), 'proxy'),
            'defaultDomain' => $proxySettings->domain,
            'secrets' => $this->deferFromHost(fn (): array => $lpod->secrets($environment)),
        ]);
    }

    /**
     * Queues the removal, which stops units and can delete volumes, so it can take longer than a
     * request may. The page shows its steps from the flashed task.
     */
    public function destroy(DestroyApplicationRequest $request, Environment $environment, string $application, #[CurrentUser] User $user, QueueApplicationRemoval $queueApplicationRemoval): RedirectResponse
    {
        Gate::authorize('operate', $environment);

        $task = $queueApplicationRemoval(
            environment: $environment,
            user: $user,
            application: $application,
            volumes: $request->boolean('volumes'),
            images: $request->boolean('images'),
            secrets: $request->boolean('secrets'),
        );

        Inertia::flash('task', ApplicationTaskData::fromModel($task)->toArray());

        return back();
    }
}
