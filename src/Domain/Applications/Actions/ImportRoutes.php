<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\DataObjects\RouteData;
use Domain\Environments\Models\Environment;
use Illuminate\Support\Facades\DB;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

/**
 * Takes a host's routes into Pods once: the ones lpod kept on its # lpod-routes: lines, as Pods 1.x and
 * install.sh set them. After that, Pods keeps them, and lpod only delivers what Pods saves. A route whose
 * hostname another application has already is left out, since a hostname can only go to one place.
 */
class ImportRoutes
{
    public function __construct(
        protected LpodClient $lpod,
    ) {}

    /**
     * Imports the host's routes, unless Pods did already.
     *
     * @throws LpodException
     */
    public function once(Environment $environment): void
    {
        if ($environment->routes_imported_at !== null) {
            return;
        }

        $routes = $this->lpod->proxyRoutes($environment)->routes;

        DB::transaction(function () use ($environment, $routes): void {
            $positions = [];
            $now = now();

            $rows = array_map(function (RouteData $route) use ($environment, &$positions, $now): array {
                $application = (string) $route->application;
                $positions[$application] = ($positions[$application] ?? -1) + 1;

                return [
                    'environment_id' => $environment->getKey(),
                    'application' => $application,
                    'role' => $route->role,
                    'host' => strtolower($route->host),
                    'upstream' => $route->upstream,
                    'main' => $route->main,
                    'via' => $route->main ? null : $route->via,
                    'position' => $positions[$application],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }, array_values(array_filter($routes, fn (RouteData $route): bool => $route->application !== null)));

            // Another request may have imported them in the meantime, which the unique keys ignore.
            DB::table('application_routes')->insertOrIgnore($rows);

            $environment->forceFill(['routes_imported_at' => $now])->save();
        });
    }
}
