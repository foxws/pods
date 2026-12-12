<?php

declare(strict_types=1);

namespace Modules\Web\Applications\Controllers;

use Domain\Applications\DataObjects\ApplicationTaskData;
use Domain\Applications\Models\ApplicationTask;
use Domain\Environments\Models\Environment;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Gate;

class ApplicationTaskController implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('auth'),
            new Middleware('verified'),
        ];
    }

    /**
     * How far an install in the background got, for the overlay that polls it. Read from the
     * database only, so polling never reaches the host.
     */
    public function show(Environment $environment, ApplicationTask $applicationTask): JsonResponse
    {
        Gate::authorize('view', $environment);

        return response()->json(ApplicationTaskData::fromModel($applicationTask));
    }
}
