<?php

declare(strict_types=1);

namespace Foundation\Providers;

use Domain\Shared\Enums\HostResource;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class RouteServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->configurePatterns();
    }

    /**
     * Names are passed to lpod on the host, so only plain names match: never an option or a path.
     */
    protected function configurePatterns(): void
    {
        foreach (HostResource::cases() as $resource) {
            Route::pattern($resource->value, $resource->pattern());
        }
    }
}
